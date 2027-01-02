<?php
/**
 * help - API Documentation for all management commands
 * 
 * @method GET
 * @url /management/help
 * @url /management/help/{commandName}
 * @auth none (public)
 * @permission documentation
 * 
 * Returns comprehensive documentation for all API commands,
 * or detailed documentation for a specific command.
 */

require_once dirname(__DIR__, 2) . '/src/classes/ApiResponse.php';

$__help_methods = require __DIR__ . '/../routes.php';

// Define commands in global scope for access from __command_help()
$GLOBALS['__help_commands'] = [
    'addRoute' => [
        'description' => 'Creates a new route with PHP page template and an empty JSON structure ([]: the visual editor shows its empty-page placeholder). Supports nested routes (e.g., "guides/getting-started") and parameterised routes via ":name" segments (e.g., "products/:slug").',
        'method' => $__help_methods['addRoute'],
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Route path (will be used in URL). Use slashes for nested routes. Use ":name" segments for path parameters (e.g., "products/:slug" matches /products/red-vase). Can use "name" as alias for simple routes.',
                'example' => 'products/:slug',
                'validation' => 'Literal segments: lowercase letters, numbers, hyphens (no leading/trailing hyphens). Param segments: ":" followed by a lowercase identifier: a lowercase letter or an underscore, then lowercase letters, digits and underscores. Max depth: 5 levels.',
                'alias' => 'name'
            ],
            'parent' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Parent route to prepend. Alternative to using slashes in route param (e.g., parent="documentation", route="commands" is equivalent to route="documentation/commands").',
                'example' => 'documentation',
                'validation' => 'Prepended as it is, its slashes trimmed; a parent that does not exist yet is created on the way, as a nested route path creates it'
            ],
            'skipExisting' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'If the requested route already exists, return 200 route.skipped with data.route and data.skipped=true without writing.',
                'default' => false,
                'example' => true
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/addRoute with body: {"route": "documentation/commands"} [HTTP 201 route.created] or {"route": "commands", "parent": "documentation"} [HTTP 201 route.created] or {"route": "products/:slug"} [HTTP 201 route.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'route.created',
            'message' => 'Route \'products/:slug\' created successfully',
            'data' => [
                'route' => 'products/:slug',
                'segments' => ['products', ':slug'],
                'depth' => 2,
                'php_file' => 'templates/pages/products/__slug/__slug.php',
                'json_file' => 'templates/model/json/pages/products/__slug/__slug.json',
                'cascade_created' => ['products'],
                'warnings' => '(optional) Array of structured conflict warnings — see notes'
            ],
            'note' => '200 route.skipped: Route already exists and skipExisting was enabled. data contains route and skipped=true. 200 route.special_page: The first segment names a special-page template (404, 500, 403 or 401), which already exists — nothing was created and no route entry is needed.'
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing route parameter (or its other name, "name")',
            '400.route.invalid_segment' => 'Invalid segment. Literal: lowercase / numbers / hyphens. Param: ":name" with a lowercase identifier.',
            '400.route.already_exists' => 'Route already exists and skipExisting was not enabled',
            '409.api.error.conflict' => 'An alias has this address, or that of a parent the call would make: it would hide the page. errors[0] is {field: route, reason: alias, value: the alias}. Nothing is made. Delete the alias first (deleteAlias), or choose another address.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '400.route.too_deep' => 'Route path exceeds maximum depth of 5 levels.',
            '400.validation.invalid_length' => 'Route path must be between 1 and 200 characters. Segment exceeds maximum length of 50.',
            '400.validation.invalid_type' => 'route, name or parent is neither a string nor a number - an array, object or boolean: errors[0].field names it. Nothing is made. An integer or float is accepted and used as its string form.',
            '500.server.operation_failed' => 'An unexpected failure while creating the route files; any directories already created are removed first. The exception message is returned.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Creates PHP template + empty JSON structure ([]), and the same for a parent page it creates on the way: data.cascade_created lists those pages, and is present only when there are any. **Filesystem mapping**: ":slug" segments become "__slug" on disk (NTFS reserves ":") via routeHelpers.php. **Conflict warnings** (non-blocking): the response data.warnings[] array surfaces situations the user should confirm. Each warning carries a machine-readable `type` (i18n key) + EN `message` fallback + structured details. Two shapes today: `route.warning.param_shadows_exact_siblings` (param route alongside existing literals — runtime-safe via specificity but worth verifying intent) and `route.warning.duplicate_param_at_depth` (two ":name" siblings — declaration order resolves, but ambiguous).'
    ],
    
    'deleteRoute' => [
        'description' => 'Deletes an existing route and its associated files (PHP and JSON). Also removes any URL aliases pointing to this route. For routes with children, requires force=true to cascade delete.',
        'method' => $__help_methods['deleteRoute'],
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Route path to delete',
                'example' => 'about-us',
                'validation' => 'Must be an existing route'
            ],
            'force' => [
                'required' => false,
                'type' => 'boolean',
                'ui_type' => 'checkbox',
                'description' => 'Force cascade deletion of route and all its children. Required when deleting a route that has nested child routes.',
                'example' => 'true',
                'default' => false
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteRoute with body: {"route": "about-us"} [HTTP 200 route.deleted] or {"route": "guides", "force": true} [HTTP 200 route.deleted]',
        'success_response' => [
            'status' => 200,
            'code' => 'route.deleted',
            'message' => 'Route \'guides\' deleted successfully (and 1 children)',
            'data' => [
                'route' => 'guides',
                'deleted_routes' => ['guides', 'guides/getting-started'],
                'deleted_files' => ['templates/pages/guides/guides.php', 'templates/model/json/pages/guides/guides.json'],
                'deleted_directories' => ['templates/model/json/pages/guides', 'templates/pages/guides'],
                'failed_files' => [],
                'aliases_removed' => ['/old-guides'],
                'page_events_cleaned' => ['guides'],
                'resolvers_cleaned' => ['guides'],
                'social_cleaned' => ['guides'],
                'policy_records_cleared' => []
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing route parameter',
            '400.route.has_children' => 'Route has child routes. Use force=true to cascade delete.',
            '404.route.not_found' => 'Route does not exist',
            '500.server.file_write_failed' => 'Failed to update the routes file: nothing was deleted, and the route still has its page. A page file that could not be deleted is not a refusal: the route is deleted, and the file is listed in data.failed_files.',
            '400.route.invalid_segment' => 'A segment of the route path is neither a literal (letters, digits, hyphens and underscores: a route an import brought can have a name addRoute would not give) nor a valid ":name" parameter segment.',
            '400.validation.invalid_length' => 'Route path must be between 1 and 200 characters.',
            '400.validation.invalid_type' => 'The route parameter is neither a string nor a number - an array, object, boolean or null. An integer or float is accepted and used as its string form.'
        ],
        'notes' => 'Deletes both PHP template and JSON page structure. Updates routes.php automatically. Also removes URL aliases, page events, the route layout config, the resolvers and the social values (setSocialPreview\'s picture and card type) of every route it deletes. A deleted route that held a generated policy page has its record forgotten, so the cookie banner stops linking to it: policy_records_cleared names which, cookie or privacy. When force=true, deletes all descendant routes recursively. data lists what went: deleted_routes, deleted_files and deleted_directories (paths relative to the project), failed_files, aliases_removed, page_events_cleaned, resolvers_cleaned, social_cleaned.'
    ],
    
    'setRouteLayout' => [
        'description' => 'Configures visibility of menu (header) and footer for a specific route. Supports inheritance from parent routes and propagation to descendants.',
        'method' => $__help_methods['setRouteLayout'],
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Route path to configure',
                'example' => 'landing or app/dashboard',
                'validation' => 'Must be an existing route'
            ],
            'menu' => [
                'required' => 'conditional',
                'type' => 'boolean',
                'description' => 'Whether to show menu (header). At least one of menu/footer required.',
                'example' => 'false',
                'validation' => 'Boolean (true/false)'
            ],
            'footer' => [
                'required' => 'conditional',
                'type' => 'boolean',
                'description' => 'Whether to show footer. At least one of menu/footer required.',
                'example' => 'false',
                'validation' => 'Boolean (true/false)'
            ],
            'propagate' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Apply settings to all descendant routes',
                'example' => 'true',
                'default' => false
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/setRouteLayout with body: {"route": "landing", "menu": false, "footer": false} [HTTP 200 route.layout_updated]',
        'success_response' => [
            'status' => 200,
            'code' => 'route.layout_updated',
            'message' => 'Layout settings updated for route',
            'data' => [
                'route' => 'landing',
                'layout' => ['menu' => false, 'footer' => false],
                'explicit' => true
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing route or both menu/footer parameters',
            '400.validation.invalid_type' => 'Invalid parameter type',
            '404.route.not_found' => 'Route does not exist',
            '400.validation.invalid_length' => 'Route path must be between 1 and 200 characters.',
            '500.server.file_write_failed' => 'The layout settings could not be saved.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Layout settings use inheritance: child routes inherit from nearest ancestor with explicit settings. Default is menu=true, footer=true. Use propagate=true to apply settings to all descendants at once: data then lists propagated_to (each descendant route given the settings) and propagated_count, when at least one was.'
    ],

    'setRouteResolver' => [
        'description' => 'Attaches, patches or clears the server-side data resolver(s) on a route. One idempotent command covers six body shapes: replace the whole entry with a single resolver or with an array of them, patch or append one slot by index, remove one slot by index, or clear the route entirely. Resolvers run before the page renders and expose their results to the template. Whole numbers outside the PHP integer range are exposed as text to preserve their digits.',
        'method' => $__help_methods['setRouteResolver'],
        'url_structure' => '/management/p/<projectId>/setRouteResolver',
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Route the resolvers attach to. It must already exist — create it with addRoute first. setRouteResolver never touches the route\'s .php / .json template files, only the resolver sidecar.',
                'example' => 'book/:id',
                'validation' => 'Leading and trailing slashes are stripped and backslashes are converted to slashes before the lookup, so "/book/:id/" and "book/:id" name the same route. An integer or float is accepted and used as its string form.'
            ],
            'resolver' => [
                'required' => false,
                'type' => 'object|array',
                'description' => 'One resolver config object, or an array of them. Omit it — or send null, {} or [] — to clear the route, or to remove one slot when combined with index. Config fields: "kind" ("data", the default, or the side-effect kinds "oauth-start", "oauth-callback", "oauth-logout"); for kind=data, "endpoint" (required, a server-callable "@apiId/endpointId" reference or "installation:help"), "buildEndpoint" (optional, for "installation:help" outside the original installation root: an anonymous server-callable HTTPS GET registry reference), "inputs" (object of input name to "param:<segment>" / "query:<key>" / a bare literal; "session:<field>" is accepted and always reads as nothing, as a resolver is given no session), "expose" (object of template variable name to a response dot-path; "" means the whole response), "cacheTTL" (non-negative integer seconds), "onMiss" ("render-empty") and "delivery" ("server" or "browser", default "browser"). Server delivery keeps the exposed values out of the browser scripts while still allowing placeholders and PHP templates to read them. Values printed by the page are public. For the oauth kinds, "provider" (a preset id or a "{:routeParam}" placeholder) and, on oauth-start only, "callback_url" — the data fields are refused on an oauth kind and vice versa.',
                'example' => '{"endpoint": "@books-api/get-book", "inputs": {"id": "param:id"}, "expose": {"book": "data"}, "cacheTTL": 3600}'
            ],
            'index' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'Targets one slot of the array shape. With a resolver object it patches slot N, or appends when N equals the current length. Without a resolver it removes slot N. It cannot be combined with an array resolver: an array replaces the whole entry while an index targets one slot, so the pair is ambiguous and is refused.',
                'example' => 0,
                'validation' => 'Must be a JSON integer. A string, a float or a negative number is refused — 1.5 and "0" are both rejected, not coerced. Patch or append accepts 0 through the current length; remove accepts 0 through length-1.'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/setRouteResolver with body: {"route": "book/:id", "resolver": {"endpoint": "@books-api/get-book", "inputs": {"id": "param:id"}, "expose": {"book": "data"}, "cacheTTL": 3600}} [HTTP 200 resolver.saved]',
        'example_installation_help' => 'POST /management/p/<projectId>/setRouteResolver with body: {"route": "command-reference", "resolver": {"endpoint": "installation:help", "expose": {"commands": "data.commands"}, "delivery": "server", "cacheTTL": 300}}. Omit inputs.command for all commands or supply a command name to read its data. Inside the installation this reads the public help response in process and uses the resolver cache. [HTTP 200 resolver.saved]',
        'example_array' => 'POST /management/p/<projectId>/setRouteResolver with body: {"route": "book/:id", "resolver": [{"endpoint": "@books-api/get-book", "inputs": {"id": "param:id"}, "expose": {"book": "data"}, "cacheTTL": 3600}, {"endpoint": "@books-api/get-chapters", "inputs": {"id": "param:id"}, "expose": {"chapters": "data.chapters"}, "cacheTTL": 60}]} (replaces the whole entry with several resolvers, which run in parallel) [HTTP 200 resolver.saved]',
        'example_patch_slot' => 'POST /management/p/<projectId>/setRouteResolver with body: {"route": "book/:id", "resolver": {"endpoint": "@books-api/get-book", "expose": {"book": "data"}}, "index": 0} (patches the first resolver and leaves the others alone) [HTTP 200 resolver.saved]',
        'example_append' => 'POST /management/p/<projectId>/setRouteResolver with body: {"route": "book/:id", "resolver": {"endpoint": "@books-api/get-chapters", "expose": {"chapters": "data"}}, "index": 2} (appends a resolver: index must equal the current length) [HTTP 200 resolver.saved]',
        'example_remove' => 'POST /management/p/<projectId>/setRouteResolver with body: {"route": "book/:id", "index": 1} (removes one resolver, shrinking the array) [HTTP 200 resolver.removed]',
        'example_clear' => 'POST /management/p/<projectId>/setRouteResolver with body: {"route": "book/:id"} (clears every resolver on the route) [HTTP 200 resolver.cleared]',
        'success_response' => [
            'status' => 200,
            'code' => 'resolver.saved',
            'message' => "Resolver saved for route 'book/:id' (replace_all_scalar, 1 resolver)",
            'data' => [
                'route' => 'book/:id',
                'resolvers' => [
                    [
                        'endpoint' => '@books-api/get-book',
                        'inputs' => ['id' => 'param:id'],
                        'expose' => ['book' => 'data'],
                        'cacheTTL' => 3600
                    ]
                ],
                'mode' => 'replace_all_scalar | replace_all_array | patch | append',
                'index' => 'the index that was targeted, or null when the whole entry was replaced'
            ],
            'note' => '200 resolver.cleared: Every resolver was removed from the route. 200 resolver.unchanged: A clear was requested but the route had no resolver attached — the idempotent no-op. 200 resolver.removed: The resolver at index was removed and the array shrank. data.removedIndex echoes the slot.'
        ],
        'error_responses' => [
            '400.validation.required' => 'The route parameter is missing, empty, or neither a string nor a number.',
            '404.route.not_found' => 'The route does not exist. Create it with addRoute first — setRouteResolver only writes the sidecar.',
            '400.validation.invalid_type' => 'index is not a non-negative JSON integer, or resolver is neither an object, an array of objects, nor null.',
            '400.validation.conflict' => 'An array resolver was combined with index. Pass a single resolver object with index to patch one slot, or an array with no index to replace the whole entry.',
            '400.resolver.index_out_of_range' => 'index targets a slot that does not exist: past the end when patching or appending (append must equal the current length), or at/past the end when removing. data.currentLength reports the length the caller should have used.',
            '400.validation.invalid' => 'Top-level resolver fields (kind, endpoint, buildEndpoint, inputs, expose, delivery, cacheTTL, onMiss, provider, callback_url) are refused even when resolver is present. Each misplaced_field error names a field to put inside resolver. For errors inside resolver, errors[] carries a field path re-pathed to resolver[N].x.y plus a resolverIndex, so each error maps back to one slot. Reasons include a missing or unregistered endpoint, an endpoint marked callableFrom="client", a kind outside the allowed set, a field that does not apply to the kind, a malformed inputs or expose name, a negative cacheTTL, an onMiss or delivery outside the allowed set, two resolvers exposing the same flat template variable (reason "collision"), and an array that mixes data with side-effect kinds (reason "mixed_kinds").',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'The resolver sidecar could not be written.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'The six body shapes are: {route, resolver} replace with one; {route, resolver: [...]} replace with several; {route, resolver, index} patch that slot; {route, resolver, index: <length>} append; {route, index} remove that slot; {route} clear all. The on-disk shape follows the length — a single resolver is stored as a scalar, several as an array — but data.resolvers in the response is ALWAYS the resulting array, empty when cleared. Every resolver on one route must be the same kind: side-effect kinds short-circuit the render with a redirect while data resolvers feed it, so a mixed array is refused. Across data resolvers, expose names share one flat template namespace and a duplicate is refused at save time; rename one expose name to keep both values. The $r0 / $r1 form uses those same expose names. An endpoint changed, by a command or by any other way, is asked anew at once; cleanResolverCache drops what the project\'s pages keep. A call that cannot be made because of a setting of the site (an endpoint that is not registered, one kept for the browser or whose method no endpoint may have, an API key that is not saved or is for another address, an address the server may not reach) sends nothing: a visitor gets the project\'s own 500 page and reads nothing of why, the reason is in PHP\'s error log, and the page itself says it in the editor\'s live-data mode, to somebody who may read the project\'s APIs, and on a development installation. Removing one slot answers 200 resolver.removed, with removedIndex in place of mode and index; clearing the route answers 200 resolver.cleared, with cleared: true in their place and resolvers empty.'
    ],

    'cleanResolverCache' => [
        'description' => 'Deletes answers this project\'s pages kept from the sources they read on the server (a data resolver with a cacheTTL), and no other project\'s, whatever it is asked. With no parameters it keeps an expired response for 30 days after expiry, as does cache-prune; the other parameters target a single endpoint, a single API, everything stored before a timestamp, or all of them.',
        'method' => $__help_methods['cleanResolverCache'],
        'url_structure' => '/management/p/<projectId>/cleanResolverCache',
        'parameters' => [
            'endpoint' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Exact endpoint reference ("@apiId/endpointId"). Deletes every cached response for that one endpoint. The most surgical option, and the highest priority — when present, the other parameters are ignored.',
                'example' => '@books-api/get-book'
            ],
            'apiId' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Deletes every cached response belonging to that API, across all of its endpoints. Ignored when endpoint is present.',
                'example' => 'books-api'
            ],
            'all' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Deletes every cached entry of the project regardless of expiry. Ignored when endpoint or apiId is present.',
                'example' => true,
                'default' => false,
                'validation' => 'Read with a boolean filter, so true/false, 1/0 and the strings "true"/"false"/"on"/"yes" are all accepted; anything else reads as false.'
            ],
            'before' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'Unix timestamp. Deletes every entry stored before it, regardless of expiry — the "drop everything older than X" sweep. Ignored when endpoint, apiId or all is present.',
                'example' => 1717900000,
                'validation' => 'Cast to an integer, which must be positive. A numeric string is accepted; 0, a negative number and a non-numeric string are refused.'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/cleanResolverCache with body: {} (housekeeping: expired entries past 30 days) [HTTP 200 cache.cleared] or {"endpoint": "@books-api/get-book"} [HTTP 200 cache.cleared] or {"apiId": "books-api"} [HTTP 200 cache.cleared] or {"before": 1717900000} [HTTP 200 cache.cleared] or {"all": true} [HTTP 200 cache.cleared]',
        'success_response' => [
            'status' => 200,
            'code' => 'cache.cleared',
            'message' => 'Resolver cache housekeeping: 12 expired entries deleted',
            'data' => [
                'deleted' => 12,
                'mode' => 'expired | endpoint | api | all | before',
                'endpoint' => '(mode=endpoint only) the endpoint reference that was cleared',
                'apiId' => '(mode=api only) the API whose entries were cleared',
                'before' => '(mode=before only) the timestamp entries were cleared before'
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_value' => 'before did not cast to a positive unix timestamp: errors[] reports the value received and what was expected. Or endpoint, apiId or before was sent in another shape (an object, a list): errors[] names the field, and nothing is cleared, since the next mode in the order below would clear what nobody asked for.'
        ],
        'notes' => 'The parameters are mutually exclusive by priority, not by refusal: endpoint wins over apiId, which wins over all, which wins over before, and no parameter at all means the housekeeping pass. Sending two therefore succeeds and applies the higher-priority one — data.mode always reports which pass actually ran. Cached responses are produced by data resolvers with a cacheTTL; see setRouteResolver. They are kept under <secure>/cache/resolver/<projectId>/, for each set of values a page is asked with, and at most max_kept_answers a project (<secure>/management/config/quota.php; 2000 where that file names none, 0 for no limit): at the limit a new answer is shown as ever, room is made for it among those whose time is over, the one over for the longest first, and with none over it is not kept. editApi, deleteApi and setApiKey (the preview key) drop an API\'s answers as well, and deleteProject all of the project\'s.'
    ],
    
    'build' => [
        'description' => 'Creates a production-ready build with compiled PHP files and optional folder renaming. One build per project: refuses while a build already exists. data.warnings reports each repeat whose source name the route does not expose.',
        'method' => $__help_methods['build'],
        'parameters' => [
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Custom build folder name. If omitted, auto-generates build_YYYYMMDD_HHMMSS.',
                'example' => 'v2-staging',
                'validation' => 'Max 100 chars, alphanumeric/dots/hyphens/underscores, must start with alphanumeric'
            ],
            'public' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Custom name/path for public folder (default: public)',
                'example' => 'public or www/v1/public',
                'validation' => 'Max 255 chars, max 5 levels deep, alphanumeric/dots/hyphens/underscores/forward-slash only. Must not name the build root itself ("." or an empty string) and must not contain, or sit inside, the secure folder.'
],
            'secure' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Custom name/path for secure folder (default: secure)',
                'example' => 'backend or app',
                'validation' => 'Max 255 chars, max 5 levels deep, alphanumeric/dots/hyphens/underscores/forward-slash only. Must not name the build root itself and must not contain, or sit inside, the public folder.'
],
            'space' => [
                'required' => false,
                'type' => 'string',
                'description' => 'PUBLIC_FOLDER_SPACE - subdirectory inside public folder for all public files (default: empty string)',
                'example' => 'web or space/v1',
                'validation' => 'Max 255 chars, max 5 levels deep, alphanumeric/dots/hyphens/underscores/forward-slash only, empty allowed'
            ],
            'include_secrets' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Carry the project\'s real secrets in the build: its OAuth client secrets, and the build keys of the APIs its pages read. Without it a placeholder stands for each, which the built site reads as not set: the deployer writes the secret in its place on the server, in <secure>/data/oauth-secrets.json or <secure>/data/api-keys.json, or sets QS_OAUTH_<PROVIDER>_CLIENT_SECRET or QS_API_<API>_KEY there (the second holds the address its key is for, a space, then the key: see setApiKey). Somebody who may set neither kind of key (setOAuthCredentials, setApiKey) may not ask for it; nor may somebody who may set one kind when the project holds build keys of the other.',
                'example' => true,
                'default' => false,
                'validation' => 'Read with a boolean filter, so true/false, 1/0 and the strings "true"/"false"/"on"/"yes" are all accepted; anything else reads as false.'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/build with body: {"public": "www/public", "secure": "app", "space": "web"} [HTTP 201 operation.success] or {"include_secrets": true} [HTTP 201 operation.success]',
        'success_response' => [
            'status' => 201,
            'code' => 'operation.success',
            'message' => 'Production build completed successfully',
            'data' => [
                'build_name' => 'build_20251206_143022',
                'build_path' => 'qs_build/build_20251206_143022',
                'build_size_mb' => 2.24,
                'compiled_pages' => ['404', 'home', 'about'],
                'total_pages' => 3,
                'skipped_pages' => [],
                'skipped_count' => 0,
                'skipped_unpublishable' => ['images/index.php'],
                'skipped_unpublishable_count' => 1,
                'skipped_files' => [['file' => 'images/index.php', 'reason' => 'type']],
                'cleaned_drawings' => ['images/map.svg'],
                'wrong_elements' => [['page' => 'home', 'element' => '0.2', 'fault' => 'list', 'part' => 'children', 'reason' => 'A node\'s children is a list of nodes, not a text.']],
                'page_events_compiled' => 0,
                'public_folder_name' => 'public',
                'secure_folder_name' => 'secure',
                'public_folder_space' => '',
                'entry_point_written' => true,
                'entry_point_verified' => true,
                'project_name' => 'h4w8tn3ra',
                'secrets_included' => [],
                'oauth' => [
                    'providers' => ['github'],
                    'missing_build_keys' => [],
                    'secrets_left_out' => ['github'],
                    'not_offered' => [],
                    'address_routes_without_keys' => false
                ],
                'api_keys' => [
                    'apis' => ['catalogue'],
                    'missing' => [],
                    'other_address' => [],
                    'left_out' => ['catalogue'],
                    'unsendable' => []
                ],
                'menu_compiled' => true,
                'footer_compiled' => true,
                'scripts_copied' => true,
                'build_date' => '2025-12-06 14:30:22',
                'readme_created' => true,
                'download_with' => 'downloadBuild'
            ]
        ],
        'error_responses' => [
            '400.validation.unsafe_param' => 'A structure contains an attribute the structure policy refuses.',
            '400.validation.invalid_type' => 'name, public, secure or space is not a string: errors[0].field names it.',
            '400.validation.invalid_format' => 'Invalid path format (check max depth and allowed characters)',
            '400.validation.shared_parent_folder' => 'The public and secure folders would overlap: one contains the other, they are the same folder, or they share a root directory. data.conflict names which (identical, secure_inside_public, public_inside_secure, shared_root).',
            '403.auth.forbidden' => 'include_secrets was asked for by someone who may set neither the project\'s OAuth keys (setOAuthCredentials) nor its API keys (setApiKey), who is told nothing of what is stored; or by someone who may set one kind while the project holds build keys of the other, which data.kinds names (oauth, api). Nothing was built',
            '409.conflict.already_exists' => 'This project already has a build - delete it first with deleteBuild. Someone facing a build that carries real keys of a kind they may not set (data.kinds) is told instead to ask somebody who may',
            '409.conflict.operation_in_progress' => 'Another build of this project is already running',
            '413.validation.size_limit_exceeded' => 'Build exceeds MAX_BUILD_SIZE_MB, the build_manifest.json about to be written counted',
            '507.quota.storage_exceeded' => 'A storage quota is configured and the finished build would put the project owner over it. The build is checked once its size is known, the build_manifest.json about to be written counted, and removed like any failed build (data.partial_build_removed).',
            '500.server.file_write_failed' => 'Failed to create build directory or copy files, or to write build_manifest.json once the build passed its last check: the build is removed like any failed one (data.partial_build_removed)',
            '500.server.internal_error' => 'Build compilation failed, OR the finished build cannot serve requests and was discarded (data.problems names what is missing)',
            '404.file.not_found' => 'The project is mono-language and its default.json translation file is missing, so the build cannot resolve any text. The build is aborted and rolled back.',
            '500.server.directory_create_failed' => 'Failed to create build directory. Failed to create timestamped build folder. Failed to create directory. Failed to create the build\'s data directory.',
            '500.server.file_not_found' => 'The installation\'s embed policy is missing (neither embed-policy.json nor its .example): the build would ship no sandbox rules. Nothing is kept.',
            '500.server.file_read_failed' => 'The site\'s pages use the project\'s keys (a sign-in, an API\'s key), and their file is there and could not be read: nothing was built, where the site would have had none (on any system but Windows the code is 500 server.data_folder_closed, and data.folders names the folder).',
            '500.server.invalid_json' => 'The installation\'s embed policy does not parse: the build would ship a policy its runtime cannot read. Or the site\'s pages use the project\'s keys (a sign-in, an API\'s key) and their file is not a JSON object. Nothing is kept.',
            '500.server.missing_extension' => 'PHP has no DOM extension on this server, which cleaning a drawing (.svg) needs, and the site holds one. data names the extension. Nothing was built. A site with no drawing builds without it.'
        ],
        'notes' => 'What the build left out, each list empty when there is nothing: skipped_files names each file of the site\'s folders that was not copied, with a reason: type (no type a site publishes), hidden, outside (it leads out of the project) or drawing (an SVG that cannot be cleaned); skipped_unpublishable says the same as texts. cleaned_drawings names the SVG files published without something their file holds. wrong_elements names each page element of a wrong shape: page, component when it is in one (told once, at the first page that places it), element (its address there), fault (node or text: the element is left out; list: the part is read as empty; attribute: it is dropped), part and reason. Compiles JSON templates to PHP using JsonToPhpCompiler and emits a self-contained single-project site: a front controller, the parameters it reads, an .htaccess that funnels requests into it, one in its secure folder that refuses every request, and the small runtime the compiled pages need. A failure to write README.txt or nginx_routes.conf discards the build with 500 server.file_write_failed. Before answering success the command checks that the finished build can actually serve - funnel target, parameters, project data, runtime, menu/footer, every route reachable at the path routing will compute, and the 404 - and DISCARDS the build with a 500 if any of that is missing. Output goes to qs_build/<name>/ inside the project - OUTSIDE its public/, so no URL reaches a build; downloadBuild is the only way to fetch one. RETENTION IS ONE BUILD PER PROJECT: a second build is refused rather than overwriting the first, so use deleteBuild between builds. A build that FAILS removes its own partial directory - refused, failed, or stopped by a fatal error such as the time or memory limit before it passes its last check. Its build_manifest.json, the mark of a complete build, is written only once the build has passed its last check, and taken off first when a build is abandoned, so what is left reads incomplete: getBuild answers complete false, and downloadBuild refuses it. If the removal fails, data.partial_build_removed is false and data.warning says what is left; remove it with deleteBuild. The manifest names nothing of the installation that made the build. FILES: the project\'s style/ and assets/ are copied through the publish allowlist, and each SVG is written as the sanitizer uploadMedia uses leaves it, however it came into the project; one already clean keeps its bytes. A file the allowlist does not permit, a hidden one, one that leads outside the project and an SVG that cannot be cleaned (it does not read as XML, it uses entities its own DTD defines, or nothing of it may be kept) are left out and named in data.skipped_unpublishable, with the reason where it is not the extension. No ZIP is stored - downloadBuild archives the folder on demand. The "space" parameter controls PUBLIC_FOLDER_SPACE - when set (e.g., "web"), all public files go inside {public}/{space}/ creating access URL like http://site.com/web/, and the document root gets its own non-browsable .htaccess since the site is not there. Public and secure folders MUST NOT overlap: neither may contain the other, be the other, or share a root directory - otherwise a deployed build would serve its own secure folder over the web. The built site stores visitor state under the REAL project id, so it shares a browser-storage namespace with the same project served at /p/<projectId>/. Uses a per-project file lock, so two requests at once cannot land two builds; another project builds meanwhile. OAUTH: a build carries the installation\'s entries of the providers the project\'s sign-in routes use (for a route that takes its provider from the address, every offered provider the project has build keys for) at <secure>/data/oauth-providers.json, and the project\'s BUILD keys at <secure>/data/oauth-secrets.json, never its preview keys. Each client id is written as it is; each secret only with include_secrets, else a placeholder: a string with spaces, which no stored secret and no provider\'s secret can be, so the built site reads it as not set - it sends nothing to the provider, answers that the sign-in is not configured and logs the file and the variable to set - while QS_OAUTH_<PROVIDER>_CLIENT_ID and _CLIENT_SECRET on the server come first, and _CLIENT_SECRET alone fills a secret the build left out. A provider without a secret (a public client) carries none either way. API KEYS: a build carries the project\'s BUILD keys at <secure>/data/api-keys.json, never its preview keys, and only those of the APIs a page\'s data resolver calls with a key: a key no page uses stays in the project. For each of these APIs the file holds the origin of its address (scheme, name and port), the one server the deployed site sends its key to, and the key, only with include_secrets, else a placeholder; it is written even when no key was ever saved. On the server QS_API_<API>_KEY comes first (the API\'s id upper-cased, every run of other characters folded to "_"; two APIs whose ids give one name are read from no variable). It holds the address its key is for, a space, then the key, as one value (https://api.example.com the-key; README.txt gives the line to copy for Apache and for nginx, quotes included), and that key goes there alone, and only while the build wrote the same origin: a site built again for another address, or another site of the same server, never sends it elsewhere (see setApiKey). The answer and build_manifest.json say what the build holds and what the deployed site lacks: secrets_included, the kinds of real key that went in (oauth, api; [] for none), and a build that carries some, or whose files were given some by hand, downloads and deletes only for someone who may set each kind it holds (see downloadBuild and deleteBuild); oauth - providers (carried), missing_build_keys (carried with no build keys), secrets_left_out (whose secret is the placeholder), not_offered (named by a route, not offered by the installation) and address_routes_without_keys; and api_keys - apis (the APIs the pages call with a key), missing (no build key saved), other_address (the one saved is for another address than the API\'s, so it is not carried), left_out (saved, and not asked for) and unsendable (the API\'s address is not https, or does not name one server plainly: the deployed site sends no key to it, unless it runs in development for a plain http one). When a secret was left out, the build\'s README.txt says how to put it in.'
    ],
    
    'getBuild' => [
        'description' => 'Returns the build of this project - manifest data, size, file count and completeness. Takes no parameters: there is one build or none.',
        'method' => $__help_methods['getBuild'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getBuild [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Build details retrieved successfully',
            'data' => [
                'exists' => true,
                'name' => 'build_20251214_084504',
                'path' => 'qs_build/build_20251214_084504',
                'complete' => true,
                'created' => '2025-12-14T08:45:04+00:00',
                'created_timestamp' => 1765701904,
                'public' => 'www',
                'secure' => 'backend',
                'space' => '',
                'multilingual' => false,
                'languages' => ['default'],
                'default_language' => 'en',
                'compiled_pages' => ['404', 'home'],
                'pages_count' => 2,
                'secrets_included' => [],
                'oauth' => [
                    'providers' => [],
                    'missing_build_keys' => [],
                    'secrets_left_out' => [],
                    'not_offered' => [],
                    'address_routes_without_keys' => false
                ],
                'api_keys' => [
                    'apis' => [],
                    'missing' => [],
                    'other_address' => [],
                    'left_out' => [],
                    'unsendable' => []
                ],
                'quicksite_version' => '<the version that made the build>',
                'size_bytes' => 3627418,
                'size_mb' => 3.46,
                'file_count' => 49,
                'download_with' => 'downloadBuild',
                'contents' => [
                    [
                        'name' => 'LICENSE',
                        'type' => 'file',
                        'size_bytes' => 35243
                    ],
                    [
                        'name' => 'www',
                        'type' => 'directory'
                    ]
                ]
            ]
        ],
        'error_responses' => [
            '404.build.not_found' => 'This project has no build'
        ],
        'notes' => 'The complete field is the completeness marker - build_manifest.json is written once the build has passed its last check and taken off first when a build is abandoned, so a build without one did not finish and should be removed with deleteBuild before building again. A manifest names nothing of the installation that made the build: a source block one holds is not answered. secrets_included names the kinds of real key the build holds: those build put in, and those its own files of keys hold besides, since a build can be served where it was made and a key written into it by hand. To find it wherever it was written, a file of keys counts as holding one unless it is empty or is, to the letter, what build writes with every key left out. oauth and api_keys are said as build says them; api_keys, which names the APIs the site reads, is answered only to someone who may read the project\'s APIs (listApiEndpoints). A build whose manifest holds no secrets_included is read as carrying every kind of key. No download URL is returned because a build is not reachable by URL; downloadBuild streams it.'
    ],
    
    'deleteBuild' => [
        'description' => 'Deletes the build of this project. Takes no parameters: there is one build or none.',
        'method' => $__help_methods['deleteBuild'],
        'parameters' => [],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteBuild with an empty body [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Build deleted successfully',
            'data' => [
                'deleted_build' => 'build_20251214_084504',
                'was_complete' => true,
                'space_freed_bytes' => 3627418,
                'space_freed_mb' => 3.46
            ]
        ],
        'error_responses' => [
            '403.auth.forbidden' => 'The build carries the project\'s real keys and the caller may not set each kind it holds (setOAuthCredentials, setApiKey); data names the command, the build and the kinds that are not theirs (data.kinds)',
            '404.build.not_found' => 'This project has no build to delete',
            '500.server.file_delete_failed' => 'Failed to delete build'
        ],
        'notes' => 'This is what unblocks build, which refuses while a build exists rather than overwriting one. A BUILD THAT CARRIES REAL KEYS deletes only for someone who may set each kind it holds (setOAuthCredentials, setApiKey): anybody else could neither fetch it nor make it again, so they are refused with 403 and told to ask somebody who may; until then they cannot build either. What a build holds is what its build_manifest.json says and what its own files of keys hold (see getBuild), so that a key written into them by hand counts; a manifest with no secrets_included list is read as naming every kind. Every other build deletes for whoever may build, and that includes an INCOMPLETE build, so a partial whose own cleanup failed is recoverable without touching the filesystem. With a single directory to remove there is no partial outcome to report.'
    ],
    
    'downloadBuild' => [
        'description' => 'Streams the build of this project as a ZIP archive. Takes no parameters: there is one build or none.',
        'method' => $__help_methods['downloadBuild'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/downloadBuild [HTTP 200 application/zip]',
        'success_response' => [
            'status' => 200,
            'code' => 'binary',
            'message' => 'Streams application/zip as an attachment named after the build. NOT a JSON envelope.',
            'data' => null
        ],
        'error_responses' => [
            '403.auth.forbidden' => 'The build carries the project\'s real keys and the caller may not set each kind it holds (setOAuthCredentials, setApiKey); data names the command, the build and the kinds that are not theirs (data.kinds)',
            '404.build.not_found' => 'This project has no build to download',
            '409.build.incomplete' => 'The build did not finish and cannot be downloaded',
            '500.server.file_write_failed' => 'Failed to create the download archive',
            '500.server.file_read_failed' => 'The download archive could not be read',
            '500.server.missing_extension' => 'PHP has no ZIP extension on this server. data names the extension.'
        ],
        'notes' => 'The ZIP is created ON DEMAND from the build folder, streamed, and removed - no archive is stored, so a download can never be stale against the build it claims to be, and an archive whose transfer the client cuts is removed too. A BUILD THAT CARRIES REAL KEYS (made with include_secrets, or with a key written into its files by hand) is a credential: it downloads only for someone who may set each kind it holds (setOAuthCredentials, setApiKey), as only they may ask for one; anybody else is refused with 403. It is judged by its build_manifest.json (one with no secrets_included list is read as naming every kind) and by its own files of keys (see getBuild) before any archive is made, then once more by the finished archive, before a byte of it is sent. Every other complete build downloads for whoever may build. A build whose pages read the installation\'s own help keeps, beside its two folders, a record of the installation it was made in (qs-installation.php): the archive leaves it out and names nothing of the installation\'s layout, and a build downloaded and put back by hand is built again where it runs to read that help in process. Errors still answer the usual JSON envelope; success answers bytes. A browser cannot fetch this with a plain link because the surface requires an Authorization header as well as the session cookie: fetch it with the header, then hand the blob to the user (the admin panel does this through QuickSiteAdmin.downloadFile).'
    ],
    
    'getCommandHistory' => [
        'description' => 'Retrieves command execution history with optional filtering and pagination. Useful for audit trails, debugging, and AI context.',
        'method' => $__help_methods['getCommandHistory'],
        'parameters' => [
            'start_date' => [
                'type' => 'string',
                'required' => false,
                'description' => 'Filter from date (inclusive). If omitted, starts seven days before today. One question reads 366 days of history at most, counting the days that have an entry.',
                'format' => 'YYYY-MM-DD',
                'example' => '2025-12-01',
                'ui_type' => 'date' // Renders date picker in admin UI
            ],
            'end_date' => [
                'type' => 'string',
                'required' => false,
                'description' => 'Filter to date (inclusive). If omitted, ends today.',
                'format' => 'YYYY-MM-DD',
                'example' => '2025-12-14',
                'ui_type' => 'date' // Renders date picker in admin UI
            ],
            'command' => [
                'type' => 'string',
                'required' => false,
                'description' => 'Filter by command name (partial match)',
                'example' => 'editStructure'
            ],
            'exact' => [
                'type' => 'boolean',
                'required' => false,
                'description' => 'If true, command is the whole name, and that command alone is kept: build, without getBuild and deleteBuild. Without command it filters nothing.',
                'default' => false,
                'example' => 'true'
            ],
            'status' => [
                'type' => 'string',
                'required' => false,
                'description' => 'Filter by result status. The log keeps successes, refused permissions, and whatever an agent that calls for a person was refused, so error finds the refusals.',
                'validation' => 'success|error',
                'example' => 'success'
            ],
            'user_id' => [
                'type' => 'string',
                'required' => false,
                'description' => 'Filter by who ran the command: their user id, as publisher.user_id answers it (exact). What an agent did for them is theirs too.',
                'example' => 'usr_a1b2c3...'
            ],
            'agent' => [
                'type' => 'string',
                'required' => false,
                'description' => 'Filter by the agent that called for a person: its id, as publisher.agent.id answers it (exact). An agent that has ended is found all the same.',
                'example' => 'agt_a1b2c3...'
            ],
            'changes_only' => [
                'type' => 'boolean',
                'required' => false,
                'description' => 'If true, leave out the commands that only read: what stays is every command that counts against the write rate, refused or not. The pagination counts what stays. Nothing less is recorded.',
                'default' => false,
                'example' => 'true'
            ],
            'page' => [
                'type' => 'integer',
                'required' => false,
                'description' => 'Page number',
                'default' => 1
            ],
            'limit' => [
                'type' => 'integer',
                'required' => false,
                'description' => 'Entries per page, from 1 to 500',
                'default' => 100,
                'max' => 500
            ],
            'dates_only' => [
                'type' => 'boolean',
                'required' => false,
                'description' => 'If true, only return list of available log dates with summary',
                'example' => 'true'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getCommandHistory?command=editStructure&status=success&limit=50 [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'data' => [
                'project' => 'h4w8tn3ra',
                'entries' => [
                    [
                        'id' => 'log_20251214_120000_abc123',
                        'timestamp' => '2025-12-14T12:00:00+00:00',
                        'command' => 'editStructure',
                        'method' => 'PATCH',
                        'params' => null,
                        'body' => [
                            'type' => 'page',
                            'name' => 'home'
                        ],
                        'publisher' => [
                            'user_id' => 'usr_a1b2c3...',
                            'name' => 'Your Name'
                        ],
                        'result' => [
                            'http_status' => 200,
                            'code' => 'operation.success'
                        ],
                        'duration_ms' => 45.2
                    ]
                ],
                'pagination' => [
                    'page' => 1,
                    'limit' => 50,
                    'total' => 150,
                    'pages' => 3
                ],
                'filters_applied' => [
                    'command' => 'editStructure',
                    'status' => 'success',
                    'page' => 1,
                    'limit' => 50
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_date' => 'start_date or end_date is not written YYYY-MM-DD, or is no day of the calendar (errors[0].reason no_such_day); or the range holds more than 366 days of history, counting only the days that have an entry (too_many_days, with days and max_days): ask for one range after another',
            '400.validation.invalid_type' => 'command, status, user_id or agent is neither a string nor a number, or exact or changes_only is neither true nor false. errors[0].field names it.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.'
        ],
        'notes' => 'PROJECT-SCOPED: returns the history of the project named by the URL marker (/management/p/<projectId>/getCommandHistory) and nothing else - there is no installation-wide view. Logs are stored in daily files under <secure>/logs/p/<projectId>/, one entry per line. By default returns last 7 days. A command whose answer is a file (a download: downloadExport, downloadBuild, exportProject without save, getSiteMap as text) is recorded with result.code operation.streamed. filters_applied.page and filters_applied.limit are the numbers applied, the same as in pagination (a limit over the maximum is held at it). publisher says who ran each command: user_id, which the log keeps, and name, the one that person has as the history is read, null once their account is gone; a log line never holds a person\'s name. When an agent called for that person, publisher.agent stands beside, {id, name}, the name it had at the call: a line without it was the person\'s own. Every command that succeeded is there, and every 403 auth.forbidden; and, for an agent, whatever it was refused, by the command, the method, the status and the code, with params and body null: nothing of what was sent. Refused lines are written two hundred an hour at most, a person\'s and each agent\'s counted apart; the one that takes the last place holds last_of_hour true, and the next ones are not written until the hour is over. The getCommandHistory command itself is not logged to prevent recursion, but where an agent is refused it. What belongs to no project (its creation, its import and its deletion, and what a person changes of their own memberships) is recorded separately in <secure>/logs/_global/, which no command reads. Sign-ins, sign-outs and account changes are not commands and are not here at all: they go to the security trail in <secure>/logs/_security/, which no command reads either. An invitation accepted or declined and a project left are written in _global and in the security trail. What a person writes to another with a member command (its note) is recorded as [redacted], in a body and in an address alike, and so is anything sent to one under a name it does not take. Request bodies are sanitized DENY-BY-DEFAULT: any key that looks like a credential (password/secret/token/credential/key/auth/authorization/signature/salt) has its value replaced with [redacted] at every depth, for every command including ones added later; the secret parameters of a command (setApiKey key; setOAuthCredentials client_secret; testApiEndpoint authToken, headers and testData) are recorded [redacted] whole, whatever they hold, in the body and in the query string, and so is each part typed in the address after the name of such a command, which reads nothing there; an address a person types (uploadMedia url, addApi and editApi baseUrl, getSiteMap baseUrl, setSiteMapConfig baseUrl and customUrls, setPrivacyHost host and privacyUrl, setPrivacyOperator noticeUrl, setApiKey origin) is recorded as its scheme, its server with its port and its path, followed by [left out: …] naming what was left out (credentials, query, fragment), in the body and in the query string, read with the whitespace around it removed; an address naming a scheme and no server, a text with no server that holds an @, or one that cannot be read, is recorded [address left out]; uploadMedia logs url, templatePhoto, description and alt from the body without file content. editStyles logs the length and a 500-byte preview of stylesheets over 5,000 bytes sent as content or css. A number too large for PHP to hold is logged as [number out of range]. After all that, a body that still weighs over 20,000 bytes as JSON is shortened: a field of more than 2,000 bytes becomes bytes (its size), preview (its first 500 characters) and _note, and the shorter fields stay whole. One entry has a most, whatever was sent: past 60,000 bytes of a body, or 10,000 of the query or of the path parameters, as the file writes them, the fields the command takes are kept, the shortest first, then the others in the order they were sent, each whole or not at all, and _note says how many were left out (the last item, in a list of path parameters).'
    ],

    'clearCommandHistory' => [
        'description' => 'Deletes command log files older than a specified date, for the project named by the URL marker only. Requires confirmation to execute.',
        'method' => $__help_methods['clearCommandHistory'],
        'parameters' => [
            'before' => [
                'type' => 'string',
                'ui_type' => 'date', // Renders date picker in admin UI
                'required' => true,
                'description' => 'Delete logs before this date (exclusive)',
                'format' => 'YYYY-MM-DD',
                'example' => '2025-12-01'
            ],
            'confirm' => [
                'type' => 'boolean',
                'required' => false,
                'description' => 'Must be true to execute deletion. Without it, shows preview of what would be deleted.',
                'example' => true
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/clearCommandHistory with body: {"before": "2025-12-01", "confirm": true} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Command history cleared successfully',
            'data' => [
                'project' => 'h4w8tn3ra',
                'deleted' => [
                    'deleted_files' => 5,
                    'deleted_entries' => 324,
                    'space_freed_bytes' => 160153,
                    'space_freed_kb' => 156.4
                ],
                'before_date' => '2025-12-01'
            ],
            'note' => '200 operation.preview: Preview: Add "confirm": true to execute deletion.'
        ],
        'preview_response' => [
            'status' => 200,
            'code' => 'operation.preview',
            'message' => 'Preview: Add "confirm": true to execute deletion',
            'data' => [
                'project' => 'h4w8tn3ra',
                'would_delete' => ['files' => 5, 'entries' => 324, 'size_kb' => 156.4],
                'dates_affected' => ['2025-11-25', '2025-11-26', '2025-11-27'],
                // Every day the project stores, not only the ones this call
                // would remove — so a caller told "0 files" can tell whether
                // they picked the wrong date or simply have nothing older.
                'stored_days' => [
                    ['date' => '2025-11-25', 'entries' => 108, 'size_bytes' => 53248],
                    ['date' => '2025-12-02', 'entries' => 61, 'size_bytes' => 29696]
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.missing_parameter' => 'Missing required parameter: before',
            '400.validation.invalid_date' => 'Invalid date format or future date',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.'
        ],
        'notes' => 'PROJECT-SCOPED: deletes only inside <secure>/logs/p/<projectId>/ for the project named by the URL marker, so clearing one project\'s history can never affect another\'s. Without confirm=true, returns a preview showing what would be deleted, plus stored_days listing every day the project holds. DELETION IS DAY-GRANULAR: history is stored one file per day and a whole day is removed at a time, and the day comes from the FILE NAME rather than from any record\'s own timestamp — editing a timestamp inside a file does not move that record to another day. A future "before" date is refused, and days are deleted strictly BEFORE the date given, so the day in progress cannot be cleared. Asks for the history category ON THAT PROJECT.'
    ],

    'editFavicon' => [
        'description' => 'Points the site favicon at an existing image in assets/images. Writes CONFIG[FAVICON_PATH]; copies nothing.',
        'method' => $__help_methods['editFavicon'],
        'parameters' => [
            'imageName' => [
                'required' => true,
                'type' => 'string|null',
                'description' => 'Filename of an existing media file in assets/images. Pass null to clear the favicon and fall back to the site default.',
                'example' => 'logo.svg',
                'validation' => 'Must exist in assets/images/ and be a favicon-capable format: ico, png, svg, gif, jpg, jpeg, webp, avif'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/editFavicon with body: {"imageName": "logo.svg"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Favicon updated successfully',
            'data' => [
                'favicon_path' => '/assets/images/logo.svg',
                'previous_path' => '/assets/images/old.png',
                'source_image' => 'logo.svg',
                'changed' => true
            ]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'Missing imageName parameter',
            '400.validation.invalid_type' => 'imageName is not a string',
            '400.validation.invalid_format' => 'Invalid filename, or a format that cannot be a favicon',
            '400.validation.invalid_length' => 'Filename exceeds 100 characters',
            '404.file.not_found' => 'Named image does not exist in assets/images/',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'Could not read or write the project config',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Stores a POINTER, not a copy: the chosen file stays where it is and no favicon.png or favicon_backup_* file is written. The value is written with var_export and the filename is validated before the write, so it lands in config.php as data. Selecting a different file REPLACES the pointer (exactly one favicon per site). Renaming the chosen file follows the pointer; deleting it clears the pointer. Because a build copies config.php verbatim, the choice travels into a built site. File validity is uploadMedia\'s job and is not re-checked here.'
    ],
    
    'editTitle' => [
        'description' => 'Updates page title for a specific route and language in the translation file (page.titles.{route} structure)',
        'method' => $__help_methods['editTitle'],
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The page whose title is set, by its route path: nested and parameter routes included (guides/installation, products/:slug). A leading or trailing slash is dropped.',
                'example' => 'home',
                'validation' => 'The rule every page command shares: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte'
            ],
            'lang' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The language of the title',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them)'
            ],
            'title' => [
                'required' => true,
                'type' => 'string',
                'description' => 'New title text for the page',
                'example' => 'Home - My Site',
                'validation' => 'Max 200 chars, no null bytes'
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/editTitle with body: {"route": "home", "lang": "en", "title": "Home - My Site"} [HTTP 200 success.title_updated]',
        'success_response' => [
            'status' => 200,
            'code' => 'success.title_updated',
            'message' => 'Page title updated successfully',
            'data' => [
                'route' => 'home',
                'language' => 'en',
                'title' => 'Home - My Site',
                'translation_key' => 'page.titles.home'
            ]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'Missing route, lang, or title parameter',
            '400.validation.invalid_type' => 'route, lang, or title must be a string',
            '400.validation.invalid_format' => 'Invalid characters in lang (path traversal blocked); a route with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment that is neither letters, digits, hyphens and underscores nor ":" and a parameter name; or the title key collides with a translation of another shape (the message is the clash\'s words; errors[] and data.collisions name it, data.language the language)',
            '400.validation.invalid_length' => 'route too long (>200 bytes), lang too long (>10) or title too long (>200 chars)',
            '404.route.not_found' => 'The route is neither a route of the project nor a special page',
            '404.file.not_found' => 'Translation file not found for language',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_read_failed' => 'Failed to read translation file',
            '500.server.file_write_failed' => 'Failed to write updated translation file',
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '500.server.invalid_json' => 'Translation file contains invalid JSON.',
            '500.server.internal_error' => 'The words could not be encoded. data.language names the language.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Updates ONE language at a time for single route. Updates page.titles.{route} key in the specified language translation file, and keeps translate/default.json in step, as setTranslationKeys does (every write on a one-language project, a write in the default language on a multilingual one): a single-language site reads default.json. Creates nested page.titles object if it doesn\'t exist. A page reads the key page.titles.<route path>, so a nested page and a parameter route\'s page have a title of their own (one title for all of a parameter route\'s values). The route must exist, and the language must be one of the project\'s.'
    ],
    
    'getRoutes' => [
        'description' => 'Returns all routes as both a nested structure and a flat list',
        'method' => $__help_methods['getRoutes'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getRoutes [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Routes retrieved successfully',
            'data' => [
                'routes' => [
                    'home' => [],
                    'guides' => [
                        'getting-started' => []
                    ]
                ],
                'flat_routes' => ['home', 'guides', 'guides/getting-started'],
                'root_routes' => ['home', 'guides'],
                'count' => 3
            ]
        ],
        'error_responses' => [],
        'notes' => 'Returns both the nested route structure (routes), the flat list of all route paths (flat_routes) and the top-level ones (root_routes). A path in flat_routes and root_routes is always text, a route named with digits only included. In routes a level is a map of names, with one exception, which JSON makes: a level whose children are named 0, 1, 2 and so on, in that order arrives as a list, so its positions are the names and an empty level is []. Useful for validation before creating menu/footer links.'
    ],
    
    'getSiteMap' => [
        'description' => 'Generates a complete sitemap of all routes × all languages. Useful for SEO sitemap.txt generation and Dashboard insights.',
        'method' => $__help_methods['getSiteMap'],
        'url_structure' => '/management/p/<projectId>/getSiteMap/{format?}',
        'parameters' => [
            '{format}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Output format (URL segment)',
                'example' => 'json',
                'validation' => 'json|text',
                'default' => 'json'
            ],
            'baseUrl' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Absolute base URL to build the sitemap entries against. First in the base-URL chain: when set and valid it wins over the resolved public base: the address the deployment declares in QS_PUBLIC_BASE_URL, else the project\'s own /p/<projectId>/ address on the host its pages answer on. A value that does not parse as a URL is ignored rather than refused.',
                'example' => 'https://example.com',
                'validation' => 'Must parse as an absolute URL'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getSiteMap [HTTP 200 operation.success] or GET /management/p/<projectId>/getSiteMap/text [HTTP 200 text/plain]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Sitemap generated successfully',
            'data' => [
                'baseUrl' => 'https://example.com',
                'multilingual' => true,
                'languages' => ['en', 'fr'],
                'defaultLang' => 'en',
                'languageNames' => [
                    'en' => 'English',
                    'fr' => 'Français'
                ],
                'routes' => [
                    [
                        'name' => 'home',
                        'path' => '/',
                        'urls' => [
                            'en' => 'https://example.com/en',
                            'fr' => 'https://example.com/fr'
                        ]
                    ],
                    [
                        'name' => 'about',
                        'path' => '/about',
                        'urls' => [
                            'en' => 'https://example.com/en/about',
                            'fr' => 'https://example.com/fr/about'
                        ]
                    ]
                ],
                'urls' => ['https://example.com/en', 'https://example.com/fr', 'https://example.com/en/about', 'https://example.com/fr/about'],
                'totalUrls' => 4,
                'coverage' => [
                    'en' => [
                        'code' => 'en',
                        'name' => 'English',
                        'isDefault' => true,
                        'hasTranslations' => true,
                        'translationKeyCount' => 150
                    ],
                    'fr' => [
                        'code' => 'fr',
                        'name' => 'Français',
                        'isDefault' => false,
                        'hasTranslations' => true,
                        'translationKeyCount' => 145
                    ]
                ],
                'routeLayouts' => [
                    'home' => [
                        'menu' => true,
                        'footer' => true
                    ],
                    'about' => [
                        'menu' => true,
                        'footer' => true
                    ]
                ],
                'routeResolvers' => [],
                'sitemapConfig' => [
                    'excludedRoutes' => [],
                    'customUrls' => []
                ]
            ]
        ],
        'text_response' => 'When format=text, returns plain text with one URL per line (Content-Type: text/plain). Suitable for saving directly as sitemap.txt for SEO crawlers.',
        'error_responses' => [
            '400.validation.invalid_format' => 'Invalid format parameter (must be text or json)'
        ],
        'notes' => 'Read-only. Use format=json (default) for programmatic access and Dashboard. Use format=text to preview or download sitemap.txt for SEO. Persisting exclusions/custom URLs and publishing sitemap.txt are setSiteMapConfig (route.write). In a multilingual project coverage gives translation key counts per language, to help identify incomplete translations, and each route\'s urls has one key per language. In a mono-language project coverage is absent, and urls has the one key default. JSON lists every route, whatever sitemapConfig excludes; only format=text applies it. routeResolvers is the routes\' resolver configs (empty when none).'
    ],

    'setSiteMapConfig' => [
        'description' => 'Persists the sitemap configuration (routes excluded from the sitemap, extra custom URLs appended to it) and optionally publishes public/sitemap.txt. Split out of getSiteMap because both writes decide what the published sitemap contains, which is an authoring capability rather than a read.',
        'method' => $__help_methods['setSiteMapConfig'],
        'url_structure' => '/management/p/<projectId>/setSiteMapConfig',
        'parameters' => [
            'excludedRoutes' => [
                'required' => false,
                'type' => 'array',
                'description' => 'Route names to keep OUT of the sitemap. Omit to leave the stored value unchanged.',
                'example' => ['legal', 'internal-preview']
            ],
            'customUrls' => [
                'required' => false,
                'type' => 'array',
                'description' => 'Extra absolute URLs to append. Values that are not valid absolute URLs are dropped and reported in rejectedUrls. Omit to leave the stored value unchanged.',
                'example' => ['https://example.com/landing']
            ],
            'save' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Also write public/sitemap.txt from the current routes plus this configuration. A value that says neither yes nor no is refused.',
                'example' => true
            ],
            'baseUrl' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Base URL for the generated entries when save is true (defaults to the resolved public base, as getSiteMap\'s does)',
                'example' => 'https://example.com'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/setSiteMapConfig with body: {"excludedRoutes":["legal"],"customUrls":["https://example.com/landing"],"save":true} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Sitemap configuration saved and sitemap.txt published',
            'data' => [
                'project' => 'h4w8tn3ra',
                'excludedRoutes' => ['legal'],
                'customUrls' => ['https://example.com/landing'],
                'saved' => true,
                'published' => true,
                'path' => 'public/sitemap.txt',
                'urlCount' => 5
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'called without the /p/<projectId>/ marker',
            '400.validation.missing_field' => 'neither excludedRoutes nor customUrls was provided',
            '400.validation.invalid_type' => 'excludedRoutes or customUrls is not an array, or save says neither yes nor no',
            '403.auth.forbidden' => 'The caller is not granted route.write in this project',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'could not persist sitemap-config.json',
            '500.operation.write_failed' => 'configuration saved, but sitemap.txt could not be generated or written',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Sending only one of excludedRoutes / customUrls merges onto the stored value rather than clearing the other. Requires route.write; getSiteMap, which reads and writes nothing, requires content.read.'
    ],

    'getSocialPreview' => [
        'description' => 'Reads what the card a shared link of the site gets is drawn from, and what each page\'s description, Open Graph and X tags will say: the site\'s social values; each page\'s values (or one page\'s), with its picture as Media holds it; per language, the page\'s title and description, its tags and the warnings per platform; and the platform table those warnings come from, each figure with its source and the date it was read.',
        'method' => $__help_methods['getSocialPreview'],
        'url_structure' => '/management/p/<projectId>/getSocialPreview',
        'parameters' => [
            'route' => [
                'required' => false,
                'type' => 'string',
                'description' => 'One page, by its route path (about-us, guides/installation, products/:slug). Omit for every page.',
                'example' => 'about-us',
                'validation' => 'The rule every page command shares: each segment letters, digits, hyphens and underscores, or ":" and a parameter name; an existing route; at most 200 bytes; no "..", backslash or NUL byte. A special page (404, 500, 403, 401) carries no social tags and is refused.'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getSocialPreview?route=about-us [HTTP 200 operation.success] or GET /management/p/<projectId>/getSocialPreview [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Social preview of page \'about-us\'',
            'data' => [
                'project' => 'h4w8tn3ra',
                'multilingual' => false,
                'languages' => ['en'],
                'site' => ['picture' => 'images/banner.png', 'xAccount' => '@example', 'themeColor' => '#336699', 'locales' => ['en' => 'GB']],
                'pages' => [
                    'about-us' => [
                        'values' => ['cardType' => 'large'],
                        'picture' => ['key' => 'images/banner.png', 'from' => 'site', 'inMedia' => true, 'path' => 'assets/images/banner.png', 'width' => 1200, 'height' => 630, 'type' => 'image/png', 'bytes' => 48211],
                        'cardType' => ['value' => 'large', 'from' => 'page'],
                        'languages' => [
                            'en' => [
                                'title' => 'About us',
                                'description' => 'Who we are and what we make.',
                                'tags' => [
                                    ['attribute' => 'name', 'name' => 'description', 'content' => 'Who we are and what we make.'],
                                    ['attribute' => 'property', 'name' => 'og:title', 'content' => 'About us'],
                                    ['attribute' => 'property', 'name' => 'og:url', 'content' => 'https://<project-host>/p/<projectId>/about-us'],
                                    ['attribute' => 'property', 'name' => 'og:image', 'content' => 'https://<project-host>/p/<projectId>/assets/images/banner.png'],
                                    ['attribute' => 'name', 'name' => 'twitter:card', 'content' => 'summary_large_image']
                                ],
                                'warnings' => [
                                    ['platform' => 'facebook', 'code' => 'title.cut', 'limit' => 60, 'actual' => 72, 'message' => 'Facebook shows about 60 characters of a title']
                                ]
                            ]
                        ]
                    ]
                ],
                'platforms' => ['facebook' => ['name' => 'Facebook', 'checked' => '2026-11-14', 'checker' => 'https://developers.facebook.com/tools/debug/', 'picture' => ['…'], 'title' => ['…'], 'description' => ['…'], 'lines' => ['…']]],
                'territories' => ['en' => ['usual' => 'US', 'codes' => ['US', 'AE', 'AG', '…']], 'fr' => ['usual' => 'FR', 'codes' => ['FR', 'BE', 'BF', '…']]]
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'called without the /p/<projectId>/ marker',
            '400.validation.invalid_value' => 'a parameter other than route (errors[0].reason unknown_field)',
            '400.validation.invalid_type' => 'route is not a string',
            '400.validation.invalid_length' => 'route longer than 200 bytes',
            '400.validation.invalid_format' => 'a route with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule',
            '404.route.not_found' => 'the route is not one of the project\'s, or is a special page (errors[0].reason special_page)'
        ],
        'notes' => 'Read-only. The tags are made by the one producer a served page calls, so they are the page\'s own, in their order, each written only when it has a value: description, og:title, og:description, og:type (website), og:url, og:site_name (the key site.name), og:locale and og:locale:alternate (each language with the territory the site gave it, else its usual one; a language with neither has none), og:image with og:image:width, og:image:height, og:image:type and og:image:alt (Media\'s description of the picture), twitter:card, twitter:site, theme-color. The page\'s value wins, else the site\'s, else what is derived: twitter:card is summary_large_image for a page with a picture and summary without. Each address is full: composed of this request\'s scheme, the host the project\'s pages answer on and the project\'s /p/<projectId>/ base, or from the address the deployment declares in QS_PUBLIC_BASE_URL (a built site composes its own when served). A placeholder ({{param:NAME}}, {{resolved:NAME}}) in a title or a description stays as written here; a served page fills it. A tag shows no formatting: a word\'s formatting markers (b, i, u, strong, em and br; see setTranslationKeys) are removed in every tag and in the title, its words kept and a line break one space, and the warnings judge that text; the description is answered as stored, markers included. picture.inMedia false names a picture that is no longer in Media: the page writes no og:image. A warning never refuses anything; its code is picture.too_small, picture.small, picture.too_large, picture.format, title.cut or description.cut, judged against each platform\'s figures in platforms (X by the card the page asks for), and a figure a platform does not publish is said so there, with the source of the value used. Each platform\'s row also says how many lines of the title and of the description its card shows on a computer and on a phone (lines; 0: not shown on that device), and which of its picture figures (min, maxBytes, shape) a picture may miss and still be shown small, beside the text (picture.thumbnail); the panel\'s Social previews page draws each card from these figures. territories gives each project language its usual territory (usual, announced when the site gives the language none) and every territory it may be given in setSocialPreview\'s locales (codes, the usual one first): the regions of the language\'s Unicode CLDR locales and its likely one, each an officially assigned ISO 3166-1 alpha-2 code; a language CLDR gives none has usual null and no codes.'
    ],

    'setSocialPreview' => [
        'description' => 'Writes what the card a shared link of the site gets is drawn from: the site\'s social values, or one page\'s, and a page\'s description in one language. A served page writes them as its description, Open Graph and X tags.',
        'method' => $__help_methods['setSocialPreview'],
        'url_structure' => '/management/p/<projectId>/setSocialPreview',
        'parameters' => [
            'route' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The page whose values are written, by its route path. Omit (or send empty) to write the site\'s values.',
                'example' => 'about-us',
                'validation' => 'The rule every page command shares: each segment letters, digits, hyphens and underscores, or ":" and a parameter name; an existing route; at most 200 bytes; no "..", backslash or NUL byte. A special page (404, 500, 403, 401) carries no social tags and is refused.'
            ],
            'picture' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The picture of the card, site-wide or the page\'s own: a file of Media\'s images, named as Media\'s list names it. Empty removes it.',
                'example' => 'images/banner.png',
                'validation' => 'images/ and a file name not starting with a dot; a file Media holds, of an image type, never SVG'
            ],
            'cardType' => [
                'required' => false,
                'type' => 'string',
                'enum' => ['large', 'small'],
                'description' => 'The card X draws: large (summary_large_image, a wide picture) or small (summary, a square thumbnail). Site-wide or the page\'s own. Empty removes it.',
                'example' => 'large'
            ],
            'xAccount' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Site only: the site\'s X account (twitter:site), with or without its @. Empty removes it.',
                'example' => '@example',
                'validation' => '@ (added when left out), then 1 to 15 letters, digits or underscores'
            ],
            'themeColor' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Site only: the theme colour (theme-color): the colour bar of a Discord card, and a phone browser\'s bar for a visitor. Empty removes it.',
                'example' => '#336699',
                'validation' => '# and 6 hexadecimal digits, or 3, each written twice (#369 is written #336699: Discord reads 6 or 8 digits alone); a colour name or a CSS function is refused'
            ],
            'locales' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Site only: each language\'s territory, for og:locale (fr with FR writes fr_FR). Merged language by language; an empty territory removes that language\'s. A language the site gives no territory announces its usual one (getSocialPreview\'s territories), and one CLDR gives none writes no og:locale.',
                'example' => ['en' => 'GB', 'fr' => 'FR'],
                'validation' => 'Each key one of the project\'s languages; each territory one of that language\'s territories in Unicode CLDR (written in capitals), the list getSocialPreview answers as territories.<lang>.codes: French takes FR, BE or CA, never AR; a language CLDR gives none (Esperanto) takes none'
            ],
            'description' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Page only. Required with lang. This is the page\'s description in that language (the key page.descriptions.<route>), for <meta name="description"> and og:description. It takes the title\'s placeholders ({{param:NAME}}, {{resolved:NAME}}). Empty removes it.',
                'example' => 'Who we are and what we make.',
                'validation' => 'At most 500 characters'
            ],
            'lang' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'The language of description; required with it, refused without it.',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them)'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/setSocialPreview with body: {"picture": "images/banner.png", "xAccount": "@example", "themeColor": "#336699", "locales": {"en": "GB", "fr": "FR"}} (the site) [HTTP 200 operation.success] or {"route": "about-us", "cardType": "large", "description": "Who we are and what we make.", "lang": "en"} (a page) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Social values of page \'about-us\' saved',
            'data' => [
                'project' => 'h4w8tn3ra',
                'route' => 'about-us',
                'values' => ['cardType' => 'large'],
                'description' => [
                    'lang' => 'en',
                    'text' => 'Who we are and what we make.',
                    'removed' => false,
                    'translation_key' => 'page.descriptions.about-us'
                ]
            ]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.project.required' => 'called without the /p/<projectId>/ marker',
            '400.validation.missing_field' => 'no value to write was sent',
            '400.validation.invalid_value' => 'a value the command refuses, named by errors[0].field: a picture not in Media, not an image or in SVG, a card type that is neither large nor small, an X account, a colour or a territory not shaped as one (reason invalid_value); a field this target does not hold, such as xAccount with a route or description without one, or lang without description (reason unknown_field)',
            '400.validation.invalid_type' => 'a value that is not a string, locales that is not an object, or a route that is not a string',
            '400.validation.invalid_length' => 'a description longer than 500 characters, or a route longer than 200 bytes',
            '400.validation.invalid_format' => 'a route with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; or the description\'s key collides with a translation of another shape (the message is the clash\'s words; errors[] and data.collisions name it, data.language the language; the social values sent with it are put back: nothing is changed)',
            '400.validation.required' => 'description sent without lang',
            '400.validation.unsupported_language' => 'lang, or a key of locales, is not one of the project\'s languages; errors[0].allowed lists what it takes',
            '403.auth.forbidden' => 'The caller is not granted route.write in this project',
            '404.route.not_found' => 'the route is not one of the project\'s, or is a special page (errors[0].reason special_page)',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'the social values or the description could not be written (a description that could not be written puts back the social values sent with it; data.language names its language)',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Requires route.write, beside setSiteMapConfig. The values live in <secure>/projects/<projectId>/data/social-preview.json: the site\'s, and each page\'s picture and card type; a value not sent is kept, a value sent empty is removed, every value is checked before anything is written. The description is a translation key, written as editTitle writes a title (translate/default.json kept in step: a single-language site reads it); removed, it leaves the language\'s file, and default.json on a single-language site or when it is the default language\'s (default.json holds the default language\'s words; removing another language\'s leaves it as it is). A page\'s value wins over the site\'s; a built site carries the values (and each picture\'s size, type and description) and writes the same tags. deleteRoute removes a deleted page\'s values. getSocialPreview answers what each page\'s tags will say and the warnings per platform.'
    ],

    'analyzeReachability' => [
        'description' => 'Analyzes route reachability via BFS from the home page. Follows written internal links in page structures, menu, and footer to find orphan routes. An address filled by a parameter, resolver or row is excluded.',
        'method' => $__help_methods['analyzeReachability'],
        'url_structure' => '/management/p/<projectId>/analyzeReachability',
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/analyzeReachability [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'All routes are reachable from home | N orphan route(s) found',
            'data' => [
                'total_routes' => 6,
                'reachable_count' => 5,
                'orphan_count' => 1,
                'reachable' => ['docs', 'get-started', 'guides', 'home', 'terms'],
                'orphans' => ['privacy'],
                'graph' => [
                    'home' => ['docs', 'get-started', 'guides', 'terms'],
                    'privacy' => ['home', 'terms']
                ],
                'global_links' => [
                    'menu' => ['home', 'docs', 'get-started', 'guides'],
                    'footer' => ['terms', 'privacy']
                ]
            ]
        ],
        'error_responses' => [],
        'notes' => 'Performs a BFS (breadth-first search) starting from the home route. Each route\'s outgoing links are computed from: (1) internal hrefs in the page JSON structure, (2) menu links (if menu is visible on that route per route-layout.json), (3) footer links (if footer is visible). The graph field shows the full adjacency list. Routes in orphans[] have no navigation path from home.'
    ],
    
    'getPreviewLink' => [
        'description' => 'For an agent alone: answers a link that opens a page of the project once, as it is now, unpublished pages too. An agent\'s token opens no page, so it asks for a link and opens it with a program that keeps cookies, or with a browser. A person signed in opens the page itself, and is refused here.',
        'method' => $__help_methods['getPreviewLink'],
        'url_structure' => '/management/p/<projectId>/getPreviewLink',
        'parameters' => [
            'page' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The page, by its route path, nested and parameter routes included: guides/installation, products/:slug. Without it, the first page.',
                'example' => 'guides/installation',
                'validation' => 'The rule every page command shares: each segment letters, digits, hyphens and underscores, or ":" and a parameter name; an existing route, or the special page 404; at most 200 bytes; no "..", backslash or NUL byte.'
            ],
            'routeParams' => [
                'required' => 'conditional',
                'type' => 'object',
                'description' => 'Required for a page whose own address holds values, one for each. In the address each is written by its name, as routeParams[slug]=oak-table.',
                'example' => '{"slug": "oak-table"}',
                'validation' => 'Every parameter of the page\'s address and no other, each a text or a number of 1 to 200 bytes, with no slash, backslash or control character, and neither "." nor "..".'
            ],
            'language' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The language to show the page in, on a site that has several. Without it, the site\'s default language.',
                'example' => 'fr',
                'validation' => 'One of the project\'s languages (getLangList).'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getPreviewLink (the first page) [HTTP 200 operation.success] or GET /management/p/<projectId>/getPreviewLink?page=guides/installation&language=fr [HTTP 200 operation.success] or GET /management/p/<projectId>/getPreviewLink?page=products/:slug&routeParams[slug]=oak-table [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Open this link now: it opens once.',
            'data' => [
                'url' => '(the page\'s address, with what opens it once)',
                'page' => 'guides/installation',
                'language' => 'fr',
                'opens_within' => '(the seconds the link waits to be opened)',
                'opens_for' => '(the seconds the project\'s pages and files can then be read)'
            ]
        ],
        'error_responses' => [
            '400.validation.invalid' => 'routeParams leaves out a value of the page\'s address, has a name it does not have, or a value that cannot stand in an address. errors[0].expected lists the names.',
            '400.validation.invalid_type' => 'page is not text.',
            '400.validation.invalid_length' => 'page is longer than 200 bytes.',
            '400.validation.invalid_format' => 'page holds "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule.',
            '400.validation.unsupported_language' => 'language is not one of the project\'s.',
            '403.preview.agents_only' => 'The caller is a person and no agent. Nothing was made.',
            '404.route.not_found' => 'page is no route of the project, or a special page that no address shows (500, 403, 401).',
            '404.file.not_found' => 'The page has no structure file.',
            '409.preview.no_address' => 'The installation gives each project a host of its own, and this project\'s id cannot be the name of one, so its pages are shown to nobody. A clone of the project gets an id that can.',
            '503.preview.link_not_made' => 'The link could not be kept, or the agent was ended meanwhile.'
        ],
        'notes' => 'It changes nothing and counts for nothing, in the write rate and in an agent\'s number. A page it opens is drawn as for any visitor, though: one that reads an outside API calls it each time, with the project\'s key. **The link opens once, within opens_within seconds:** the first request spends it, and is answered a redirect to the same address without it, with a cookie. Follow the redirect and send the cookie back: a browser does both, a program is told to. Give it to a browser as the address of a new tab: on an installation of one address, a link that a browser says another page led to is used up and opens nothing. For opens_for seconds that cookie then reads this one project\'s pages and files, and nothing else: no other project, no command, nothing of the panel. It ends with the agent, at once. When a page stops opening, ask for another link. **Whoever opens the link first reads the project**, so open it at once and write it nowhere: it is in this answer alone. The project\'s history says that a link was asked for, by whom and to which page, and never holds the link. The agent\'s token never goes in an address, nor in a browser. The page 404 is answered with the status 404, as a visitor gets it.'
    ],

    'getStructure' => [
        'description' => 'Retrieves the JSON structure for a page, menu, footer, or component. Supports node identifiers for targeted retrieval.',
        'method' => $__help_methods['getStructure'],
        'url_structure' => '/management/p/<projectId>/getStructure/{type}/{name?}/{option?}',
        'parameters' => [
            '{type}' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Type of structure to retrieve (URL segment)',
                'example' => 'page',
                'validation' => 'Must be one of: page, menu, footer, component'
            ],
            '{name}' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Name (required for page/component, optional for menu/footer). A page is named by its route path, nested and parameter routes included: guides/installation, products/:slug.',
                'example' => 'home',
                'validation' => 'A page: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            '{option}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Optional: "showIds" to give each node its _nodeId, the id the editing commands take, "summary" for tree overview, or a nodeId (e.g., "0.2.1") to get specific node',
                'example' => 'showIds or summary or 0.2.1',
                'validation' => 'Either "showIds", "summary", or dot-notation number (0, 0.1, 0.1.2, etc.)'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getStructure/page/home [HTTP 200 operation.success] or GET /management/p/<projectId>/getStructure/page/home/showIds [HTTP 200 operation.success] or GET /management/p/<projectId>/getStructure/page/home/summary [HTTP 200 operation.success] or GET /management/p/<projectId>/getStructure/page/home/0.2.1 [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Structure retrieved successfully',
            'data' => [
                'type' => 'page',
                'name' => 'home',
                'structure' => '(JSON structure; with showIds, _nodeId on each node an id reaches: every one but the root of a component and the nodes in slots)',
                'file' => 'templates/model/json/pages/home/home.json',
                'nodeIds' => 'included, or: not included (add /showIds to URL)'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing type or name in URL',
            '400.validation.invalid_format' => 'Invalid type or option format; a page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment that is neither letters, digits, hyphens and underscores nor ":" and a parameter name. A component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '404.route.not_found' => 'Page does not exist: neither a route of the project nor a special page',
            '404.file.not_found' => 'Structure file not found',
            '404.node.not_found' => 'Node not found at specified identifier',
            '500.server.file_write_failed' => 'Failed to read structure file',
            '400.validation.invalid_length' => 'The type parameter is longer than the longest allowed type name, or a page name exceeds 200 bytes.',
            '400.validation.invalid_type' => 'The type parameter is not a string, or the name parameter is neither a string nor a number. An integer or float name is accepted and used as its string form.',
            '400.validation.invalid_value' => 'The type parameter is not one of menu, footer, page, component.',
            '500.server.internal_error' => 'Invalid JSON in structure file.'
        ],
        'notes' => 'Node identifiers use 0-indexed dot notation: "0.2.1" = root\'s 1st child → 3rd child → 2nd child. _nodeId is the id that editNode, addNode, moveNode, deleteNode, duplicateNode and editStructure take for that very node, the same in /showIds, in /summary and in the part a nodeId answers. A node no id reaches carries none: the root of a component, and what stands in the slots of a placed one. Use specific nodeId to retrieve just that node. /summary answers type, name, summary and note; a nodeId answers type, name, nodeId and node; neither answers type, name, structure, file and nodeIds. **Component vs Page structure**: Pages/menu/footer have an ARRAY root where "0", "1", "2" are root elements. Components have a single OBJECT root with no node ID of its own and its children are "0", "1", "2". This affects all node operations (addNode, editNode, deleteNode, moveNode).'
    ],

    'getRepeatEntry' => [
        'description' => 'Answers what one entry of a list holds, before a page repeats an element over it: the first entry, or the one key names, each field with its path, its kind and its value. It runs the one source of the page that exposes the name, as a visit does.',
        'method' => $__help_methods['getRepeatEntry'],
        'url_structure' => '/management/p/<projectId>/getRepeatEntry',
        'parameters' => [
            'page' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The page whose data is read, by its route path, nested and parameter routes included: guides/installation, products/:slug.',
                'example' => 'products',
                'validation' => 'The rule every page command shares: each segment letters, digits, hyphens and underscores, or ":" and a parameter name; an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte.'
            ],
            'from' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The list, written as a repeat stores it (see editStructure): resolved:NAME for a name a source of the page exposes (resolved:r0/NAME for the first source), or row:ALIAS.value for the entry of a repeat around nodeId, each followed by the path of a list further in.',
                'example' => 'resolved:products or row:product.value/sizes',
                'validation' => 'NAME and ALIAS start with an ASCII letter or underscore and continue with ASCII letters, digits or underscores. A slash stands before each name of the path. Use ~1 for a slash and ~0 for a tilde in a name.'
            ],
            'nodeId' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'The element the list is for. Required when from starts with row:, and read for nothing else. The entry is looked for in the repeats around this element, as the page is stored, and its own repeat is not one of them.',
                'example' => '0.1.0.2',
                'validation' => 'Dot-notation numbers (0, 0.1, 0.1.2, etc.)'
            ],
            'key' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The entry to read, by its key, in place of the first. The keys of a plain list start at 0.',
                'example' => '3',
                'validation' => 'The exact key. One the list does not hold answers state empty.'
            ],
            'routeParams' => [
                'required' => false,
                'type' => 'object',
                'description' => 'One value for each parameter of the page\'s own address, for a source that reads it. In the address each is written by its name, as routeParams[slug]=oak-table.',
                'example' => '{"slug": "oak-table"}',
                'validation' => 'Only the parameters of the page\'s address, each a text or a number.'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getRepeatEntry?page=products&from=resolved:products (the page products exposes products) [HTTP 200 operation.success] or GET /management/p/<projectId>/getRepeatEntry?page=products&from=row:product.value/sizes&nodeId=0.1.0.2 (a list in the entry of the repeat named product, around that element) [HTTP 200 operation.success] or GET /management/p/<projectId>/getRepeatEntry?page=products/:slug&from=resolved:related&routeParams[slug]=oak-table (a page with a parameter) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'One entry of 24, 7 field(s)',
            'data' => [
                'state' => 'ready',
                'page' => 'products',
                'from' => 'resolved:products',
                'source' => ['ref' => '@shop/products', 'api' => 'Shop', 'endpoint' => 'Products'],
                'count' => 24,
                'key' => '0',
                'fields' => [
                    ['path' => '/name', 'kind' => 'string', 'value' => 'Oak table'],
                    ['path' => '/price', 'kind' => 'number', 'value' => '249.5'],
                    ['path' => '/in_stock', 'kind' => 'boolean', 'value' => 'true'],
                    ['path' => '/description', 'kind' => 'string', 'value' => '(its first 200 characters)', 'cut' => true],
                    ['path' => '/sizes', 'kind' => 'array', 'count' => 3],
                    ['path' => '/maker', 'kind' => 'object'],
                    ['path' => '/maker/name', 'kind' => 'string', 'value' => 'North Workshop']
                ]
            ],
            'note' => 'Every state is a 200 operation.success. ready: the source answered, or an earlier answer is still good. kept: the source cannot be read now, and the entry comes from its last good answer. empty: there is no entry, since the list is empty, holds none under key (count then says how many it has), or the path leads to nothing. not_a_list: the name holds one value, a text, a number or a boolean. down: the source gives no usable answer (it is not found, does not answer in time, answers 429 or 5xx, or its answer is no JSON or over the size a page with a repeat accepts) and no earlier one is kept. refused: the source answered with the HTTP status given in data.status. misconfigured: a setting of the site stops the call, and data.reason says which to a caller who may run listApiEndpoints. fields is empty in the last five.'
        ],
        'error_responses' => [
            '400.validation.invalid_type' => 'page is missing, or is not text.',
            '400.validation.invalid_length' => 'page is longer than 200 bytes.',
            '400.validation.invalid_format' => 'page holds "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule.',
            '400.validation.invalid' => 'errors[0].field names the parameter: from (missing, not written as a repeat stores it, or naming no repeat around nodeId), nodeId (missing or malformed while from starts with row:), key (not text) or routeParams (a name the page\'s address does not have, or a value that is neither a text nor a number).',
            '403.quota.agent_budget_reached' => 'The caller is an agent that has made every change its person gave it. The source was not asked, and there is no Retry-After (see limits.agent_changes in the overview).',
            '404.route.not_found' => 'page is neither a route of the project nor a special page.',
            '404.file.not_found' => 'No source of the page exposes the name from starts with (errors[0].field from).',
            '429.quota.rate_limited' => 'A window of the write rate is used up (see limits.write_rate in the overview). The source was not asked. data carries retry_after (seconds) and the window, and Retry-After is sent.'
        ],
        'notes' => 'It changes nothing, and still counts as one change in the write rate and in an agent\'s number, as testApiEndpoint does, since it has the server ask another one. It is the one GET that counts, and holds no lock of the project. It is granted with the commands that write a page\'s content, since it shows fields that no page shows yet. A field\'s path is what follows value in a placeholder: /maker/name is {{row:product.value/maker/name}} for an entry named product. An empty path is the entry itself, when it is one value or a list. kind is string, number, boolean, null, array or object. value is the text a page would write, cut at 200 characters, and cut is then true. An array says count in its place, and an object nothing, since its own fields follow it. At most 64 fields are answered, eight names deep. A name longer than 100 bytes, or with a brace or a control character, is left out. count is how many entries the list has. lists is there when the data is not a plain list: the lists it holds, each with the path to add to from and its count. source.ref is the reference the resolver holds. source.api and source.endpoint are names for a caller who may run listApiEndpoints, and null for any other and for installation:help. Nothing of the caller\'s request goes to the source: no cookie, no session, and no parameter but the values of routeParams. A source that needs a signed-in visitor answers here as to a stranger, and a resolver input read from the query string reads as missing. The source\'s whole answer, its headers and its key are never answered. The resolver\'s onMiss changes nothing here: a source that fails says its state.'
    ],

    'editStructure' => [
        'description' => 'Updates JSON structure for page/menu/footer/component. Supports targeted node editing via nodeId parameter.',
        'method' => $__help_methods['editStructure'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Type of structure to update',
                'example' => 'page',
                'validation' => 'Must be one of: page, menu, footer, component'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Name (required for page/component). A page is named by its route path, nested and parameter routes included: guides/installation, products/:slug.',
                'example' => 'home',
                'validation' => 'A page: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'structure' => [
                'required' => 'conditional',
                'type' => 'array/object',
                'description' => 'JSON structure. Full replacement if no nodeId, single node if nodeId provided. A page tag can declare a repeat over a resolver collection. A component node names the component in its component field. When rendered, its data object supplies matching keys for the referenced component\'s {{name}} slots. Not required for action=delete.',
                'example' => '{"tag": "h2", "children": [{"textKey": "title"}]}',
                'validation' => 'Must be valid JSON, max 10,000 nodes, max 50 levels deep. A page tag takes repeat with from, as and an optional literal string key. The source starts with resolved:NAME or row:ALIAS.value and can take slash-separated names. Use ~1 for a slash and ~0 for a tilde. The alias starts with an ASCII letter or underscore and continues with ASCII letters, digits or underscores. Do not reuse an enclosing alias. At most four nested repeats. A placeholder is {{row:ALIAS.value}}, {{row:ALIAS.key}} or {{row:ALIAS.position}}. An entry field uses a slash-separated path after value inside the braces. Row placeholders can appear in raw text, title, alt, aria-label, link href and image src. An address takes a row value as the whole address, or as a whole path segment, query value or fragment after a fixed site-relative path or fixed HTTPS host. A fragment may also stand alone. A repeat can contain a component placement with a literal name. Its data must be valid at every place it reaches in the bound component tree. A component definition cannot declare a repeat. Generated policy blocks, data-state-list and a fixed id that would occur more than once are refused.'
            ],
            'nodeId' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Target node identifier for surgical edits (e.g., "0.2.1"). When provided, only that node is affected. Required with action delete, insertBefore or insertAfter.',
                'example' => '0.2.1',
                'validation' => 'Dot-notation numbers (0, 0.1, 0.1.2, etc.)'
            ],
            'action' => [
                'required' => false,
                'type' => 'string',
                'description' => 'What to do with the node nodeId names. Delete, insertBefore and insertAfter need a nodeId and are refused without one; with no nodeId, update is the full replacement.',
                'default' => 'update',
                'example' => 'update or delete or insertBefore or insertAfter',
                'validation' => 'Must be: update (replace node), delete (remove node), insertBefore, insertAfter. Anything else is refused, with or without a nodeId.'
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/editStructure with body: {"type": "page", "name": "home", "structure": [{"tag": "h1", "children": [{"textKey": "home.title"}]}]} (the whole page) [HTTP 200 operation.success] or {"type": "page", "name": "home", "nodeId": "0.2", "structure": {"tag": "p", "children": [{"textKey": "home.a"}]}} (one node) [HTTP 200 operation.success] or {"type": "page", "name": "home", "nodeId": "0.2", "action": "delete"} (removes that node) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Structure updated successfully',
            'data' => [
                'type' => 'page',
                'name' => 'home',
                'file' => 'templates/model/json/pages/home/home.json',
                'structure_size' => 1,
                'node_count' => 2,
                'created' => false
            ],
            'note' => 'created is true when this call made the component; a page, the menu and the footer are always there already.'
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing type, name, or structure parameter; or nodeId, when action is delete, insertBefore or insertAfter. Nothing is written.',
            '400.validation.invalid_format' => 'Invalid type, nodeId format, or structure format. Also returned when A component reference in the structure is not a bare component name. It must start with a letter, then letters, digits, hyphens and underscores, up to 64 characters - never a path. errors[0].expected states the rule. A component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
'400.validation.blocked_tag' => 'The structure holds something the renderer would refuse: a blocked or non-allowlisted tag, an attribute NAME outside [letters, digits, underscore, colon, hyphen], a raw on* handler (use {{call:...}} syntax), or a disallowed URL scheme (only http, https, mailto, tel). The message names the offender.',
            '400.operation.failed' => 'Node operation failed (e.g., node not found)',
            '404.route.not_found' => 'Page does not exist',
            '404.file.not_found' => 'Structure file not found',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). For a page, the cap counts the JSON as stored, including indentation. data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'Failed to write structure file',
            '500.server.internal_error' => 'Failed to encode structure to JSON',
            '400.validation.invalid_length' => 'The type parameter is longer than the longest allowed type name, or a page name exceeds 200 bytes.',
            '400.validation.invalid_type' => 'The structure parameter is not an object or array of objects, the type parameter is not a string, or the name parameter is neither a string nor a number. An integer or float name is accepted and used as its string form.',
            '400.validation.invalid_value' => 'The type parameter is not one of menu, footer, page, component; or action is not one of update, delete, insertBefore, insertAfter, in either mode. Nothing is written. The allowed set is echoed in errors[].allowed.',
            '400.validation.reserved_attribute' => 'A node carries an attribute starting with "data-qs-", which is reserved for QuickSite. Use a different prefix such as "data-custom-" or "data-app-". The offending attribute and its node are named in errors[].',
            '500.server.directory_create_failed' => 'Failed to create components directory.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Two modes: (1) Full replacement - sends complete structure. (2) Targeted edit - use nodeId to modify single node. Use getStructure/page/name/showIds to see node identifiers first. Actions: update (replace), delete (remove), insertBefore/insertAfter (add sibling); the last three need a nodeId. A page, menu, footer or component left empty, by a full replacement with [] or by deleting its last node, is saved empty: nothing is added in its place. An empty component draws nothing where it is placed, on the site and in a build, and stays a component: deleteComponent deletes one. Its first element, added at "root", is put inside a plain <div>, as a component has one root node; when that <div>, with nothing else on it, loses its last element, the component is empty again. A full replacement answers type, name, file, structure_size, node_count and created; a targeted edit answers type, name, nodeId, action, insertedAt (the new node\'s index, after an insert) and file. Security: max 10,000 nodes, max 50 levels deep. **Component node paths**: For type=component, the root object has no node ID and children are "0", "1", etc. This differs from pages where root elements are "0", "1". **Repeats**: A row provides value, key and position. A list key starts at 0 and position starts at 1. A referenced name that the route does not expose appears in data.warnings with route, node, from and message. A malformed repeat or an out-of-scope placeholder refuses the write. A missing selected key draws nothing. getRepeatEntry answers what an entry holds, each field with the path to write after value. The visual editor saves a repeat with editStructure on one node and shows a single template. A repeat refusal includes a stable reason starting with repeat_ in errors alongside the node and attribute.'
    ],
    
    'getTranslation' => [
        'description' => 'Retrieves translations for a single language',
        'method' => $__help_methods['getTranslation'],
        'url_structure' => '/management/p/<projectId>/getTranslation/{lang}',
        'parameters' => [
            '{lang}' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The language to read (URL segment)',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them), or the literal "default" — the mono-language translation file'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getTranslation/en [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translation retrieved successfully',
            'data' => [
                'language' => 'en',
                'translations' => '(translation object)',
                'file' => 'translate/en.json'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing language code in URL',
            '400.validation.invalid_format' => 'Language code contains invalid characters',
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '404.file.not_found' => 'No default.json in a mono-language project (a project language whose file does not exist yet answers 200 with no translations)',
            '500.server.file_write_failed' => 'Failed to read translation file',
            '400.validation.invalid_length' => 'Language code must not exceed 10 characters.',
            '400.validation.invalid_type' => 'The language parameter must be a string.',
            '500.server.internal_error' => 'Invalid JSON in translation file.'
        ],
        'notes' => 'Returns translations for a single language. Use language="default" in mono-language mode to access default.json.'
    ],
    
    'getTranslations' => [
        'description' => 'Retrieves translations for all languages (mode-aware)',
        'method' => $__help_methods['getTranslations'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getTranslations [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translations retrieved successfully',
            'data' => [
                'translations' => [
                    'en' => '(translation object)',
                    'fr' => '(translation object)'
                ],
                'languages' => ['en', 'fr'],
                'multilingual_enabled' => true,
                'mode' => 'multilingual',
                'count' => 2,
                'default_language' => 'en'
            ]
        ],
        'error_responses' => [
            '404.file.not_found' => 'No translation files found',
            '500.server.internal_error' => 'Failed to load any translation files.'
        ],
        'notes' => 'A project with two or more languages is multilingual (getLangList\'s multilingual_enabled): this returns its language files (en.json, fr.json, etc.), and default_language is the project\'s default language (getLangList\'s). A project with one language: only default.json, the file its pages read, under the key default, with languages ["default"] and default_language "default". Response includes multilingual_enabled and mode (multilingual or mono-language).'
    ],
    
    'setTranslationKeys' => [
        'description' => 'Sets/updates specific translation keys (merge by default, or replace entire file)',
        'method' => $__help_methods['setTranslationKeys'],
        'parameters' => [
            'language' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The language to write',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them), or the literal "default" — the mono-language translation file'
            ],
            'translations' => [
                'required' => true,
                'type' => 'object',
                'description' => 'Translation keys to add or update (existing keys preserved unless replace=true). A text may carry its own formatting as markers, stored as written: b, i, u, strong and em in pairs and br alone, each written lowercase with no attribute and no space inside its angle brackets, the pairs nested and closed; a backslash right before a marker keeps it as text. A page draws them in a text node and removes them, keeping the words, wherever formatting cannot show (an attribute, the title, the link-preview tags, an option\'s text); anything else that looks like markup shows as written.',
                'example' => '{"menu": {"home": "Home"}, "home": {"lead": "my very <b>bold words</b>"}}',
                'validation' => 'Must be valid JSON object'
            ],
            'replace' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'If true, replaces the language file and removes its dropped words from the fallback file where writes are copied there.',
                'example' => 'true',
                'default' => false,
                'validation' => 'Boolean value'
            ],
            'keep' => [
                'required' => false,
                'type' => 'array',
                'description' => 'With replace only: dotted groups of the file that survive the replace. The translations sent win where they name the same key. The named groups also survive in the fallback file where a replace updates it.',
                'example' => '["consent", "storage.desc"]',
                'validation' => 'A list of dotted group names; refused without replace: true'
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/setTranslationKeys with body: {"language": "en", "translations": {"home": {"title": "New Title"}}} [HTTP 200 operation.success]',
        'example_replace' => 'PATCH /management/p/<projectId>/setTranslationKeys with body: {"language": "en", "replace": true, "translations": {"site": {"name": "My Site"}}} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translation keys updated successfully',
            'data' => [
                'language' => 'en',
                'file' => 'translate/en.json',
                'keys_added' => 2,
                'keys_updated' => 1,
                'keys_unchanged' => 'preserved',
                'default_synced' => true
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing language or translations parameter',
            '400.validation.invalid_format' => 'Invalid translation format',
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'Failed to write translation file',
            '400.validation.invalid_length' => 'Language code must not exceed 10 characters. Translation data too large (max 5MB).',
            '400.validation.invalid_type' => 'The language parameter must be a string. The translations parameter must be an object/array.',
            '500.server.internal_error' => 'The translation file could not be written for a reason other than a failed write or invalid JSON; the underlying reason is returned in the message.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'SAFE by default: Merges with existing translations. Use language="default" in mono-language mode to edit default.json. New keys are added, existing keys are updated, other keys are preserved. Set replace=true to replace the language file. In the fallback, the words dropped by that replacement are also removed where writes reach it, and keep protects the named groups. default_synced says whether translate/default.json was kept in step, as a single-language site reads it: on a one-language project every write is copied there, on a multilingual one a write in the project\'s default language alone. A key may not be both a word and a group: a write that would turn a word into a group or a group into a word, in the language\'s file or in that copy, is refused (400 validation.invalid_format, errors listing each clash with its path) and nothing is written. A value that is neither a text, a number nor a group (true, false, null) is left out, and what its key holds stays, with replace too: left_out then names each by its key, its reason (not_text) and its type, and the answer has no such field when nothing was. A number is drawn as it is written. A list is a group whose words are named by their place (steps.0). A group sent over a word, or a word over a group, is a clash and refuses the call.'
    ],
    
    'deleteTranslationKeys' => [
        'description' => 'Deletes specific translation keys from a language file',
        'method' => $__help_methods['deleteTranslationKeys'],
        'parameters' => [
            'language' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The language to delete keys from',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them), or the literal "default" — the mono-language translation file'
            ],
            'keys' => [
                'required' => true,
                'type' => 'array',
                'description' => 'Array of keys to delete (supports dot notation)',
                'example' => '["home.old_key", "footer.deprecated", "menu.removed_item"]',
                'validation' => 'Each key must be a non-empty string'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteTranslationKeys with body: {"language": "en", "keys": ["home.old_key", "deprecated_section"]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translation keys deleted successfully',
            'data' => [
                'language' => 'en',
                'file' => 'translate/en.json',
                'deleted' => ['home.old_key'],
                'deleted_count' => 1,
                'not_found' => ['nonexistent.key'],
                'not_found_count' => 1,
                'default_synced' => true
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing language or keys parameter',
            '500.server.file_write_failed' => 'Failed to write translation file',
            '400.validation.invalid_format' => 'Language code contains invalid characters.',
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '400.validation.invalid_length' => 'Language code must not exceed 10 characters.',
            '400.validation.invalid_type' => 'The language parameter is not a string, the keys parameter is not an array, or one of its entries is not a string. The offending index is named in errors[].',
            '500.server.file_read_failed' => 'Failed to read translation file.',
            '500.server.internal_error' => 'Failed to parse translation file. Failed to encode translations to JSON.'
        ],
        'notes' => 'Supports dot notation for nested keys. Use language="default" in mono-language mode. Empty parent objects are automatically cleaned up after deletion. The keys also leave translate/default.json where setTranslationKeys copies a write of that language: on a one-language project every delete, on a multilingual one a delete in the project\'s default language alone, never with language="default" itself; default_synced says whether translate/default.json was written. A key counts as deleted when it left either file, and the delete still clears translate/default.json when the language\'s own file does not exist. When no file holds any requested key, the command returns 200 with deleted empty and not_found listing the requested keys, and leaves the files untouched.'
    ],
    
    'getLangList' => [
        'description' => 'Returns the project\'s languages, its default language, and whether it is multilingual',
        'method' => $__help_methods['getLangList'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getLangList [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Language list retrieved successfully',
            'data' => [
                'multilingual_enabled' => true,
                'languages' => ['en', 'fr'],
                'default_language' => 'en',
                'language_names' => [
                    'en' => 'English',
                    'fr' => 'Français'
                ]
            ]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'Configuration not loaded.'
        ],
        'notes' => 'Returns configuration from config.php. Useful for UI language selectors and checking current mode. multilingual_enabled is true when the project has two or more languages: the switch is the language count, and nothing else is stored (addLang adding the second language and deleteLang removing down to one change it). language_names gives each of the project\'s codes its name from the installation\'s language list (the code itself when the list does not hold it): a project stores codes only.'
    ],

    'getLanguageList' => [
        'description' => 'Returns the installation\'s language list: every language a project can add, with its name — and the installation\'s default language, the one a new project starts in when none is chosen. It belongs to the installation, not to a project, so it is called without a project marker — for the languages a project has, use getLangList.',
        'method' => $__help_methods['getLanguageList'],
        'url_structure' => '/management/getLanguageList',
        'parameters' => [],
        'example_get' => 'GET /management/getLanguageList [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Language list retrieved successfully',
            'data' => [
                'languages' => [
                    ['code' => 'en', 'name' => 'English'],
                    ['code' => 'fr', 'name' => 'Français'],
                    ['code' => 'es', 'name' => 'Español'],
                    '... one entry per language in the list'
                ],
                'default_language' => 'en'
            ]
        ],
        'error_responses' => [],
        'notes' => 'The list belongs to the installation: <secure>/management/config/languages.json when the installation has made its own copy of the shipped languages.json.example beside it, and the shipped list otherwise — so two installations can answer differently, and nothing a project does changes it. The shipped list holds every ISO 639-1 language and the most widely used languages that have only a three-letter code. Each entry has a "code" — an ISO 639 code as BCP 47 writes it: two letters, or three when the language has no two-letter code — and a "name", the language\'s own name (e.g. "Français", "日本語"), which is what QuickSite shows for that language everywhere. A NEW language must be in the list: createProject, addLang, importProject and setDefaultLang on a one-language project refuse a code it does not hold. Pair it with getLangList to show which of them a project already has. "default_language" is the installation\'s default language: the language a new project starts in when none is chosen — createProject\'s default and the one the admin panel preselects for a new project. An imported archive names its own languages. The operator sets it in <secure>/management/config/default-language.php (the shipped default-language.php.example documents it, and setup.sh / setup.bat offer it). It is en when that file is absent, and also when the file cannot be used — unreadable, broken, or naming a code the list does not hold — which is written to the PHP error log. A project that already exists never reads it.'
    ],
    
    'listSiteTemplates' => [
        'description' => 'Lists the site templates a site can start from, with the fields a run of one may ask for. Any signed-in caller can read the catalogue without a project.',
        'method' => $__help_methods['listSiteTemplates'],
        'url_structure' => '/management/listSiteTemplates',
        'parameters' => [
            'lang' => [
                'type' => 'string',
                'required' => false,
                'description' => 'The panel language the names come in. When it is left out, or names a language the panel does not have: the first language of the request\'s Accept-Language header, then English. The answer\'s language says which it was. The language a person picked for the panel is neither read nor changed.',
                'example' => 'fr',
            ],
        ],
        'example_get' => 'GET /management/listSiteTemplates?lang=fr [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Site template catalogue retrieved successfully',
            'data' => [
                'language' => 'Resolved panel language code',
                'kinds' => 'Ordered list of value and translated label pairs',
                'templates' => 'Ordered entries with id, icon, title, description, kind, languages, dark, asks, hash, picture and preview. For an installation-help template, asks includes externalHelp and helpAddress. A preview with missing sample data lists the affected pages in missingSamples',
                'fields' => 'Ordered entries with id, type, label, help, placeholder, validation, condition (when the field is asked, or null), required and default: what Start from a template takes beside the template itself',
                'imageBase' => 'Root-relative base for template pictures',
                'previewBase' => 'Root-relative base for template previews',
            ],
        ],
        'error_responses' => [],
        'notes' => 'picture is a filename or null. Append the encoded filename to imageBase. preview is null or contains themes, languages, pages and scripts. Append the encoded template id, theme, language and page with .html to previewBase, separated by slashes. A stale preview is null while its template remains listed. asks names the facts the template uses, each the id of one of the fields. A field\'s label, help and placeholder come in the answer\'s language, help and placeholder empty when it has none; its validation is null when its value is not checked, else it holds minItems, maxItems, minLength, maxLength, min, max or pattern, a pattern the whole value has to match. If supplied, validation.patternMessage gives the message for a mismatch in the resolved panel language. Invalid template files are omitted. This command does not count against the write rate.',
    ],

    'checkStructureMulti' => [
        'description' => 'Scans all structures (pages, menu, footer, components) for lang-specific content. Use before removing a site\'s languages down to one with deleteLang.',
        'method' => $__help_methods['checkStructureMulti'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/checkStructureMulti [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Found 4 multilingual-specific pattern(s). Review before removing the languages down to one.',
            'data' => [
                'status' => 'has_multilingual_content',
                'total_findings' => 4,
                'findings_by_source' => [
                    'page:home' => [
                        [
                            'path' => '0.children.1.params.href',
                            'pattern' => '?lang= query parameter',
                            'match' => '?lang=en',
                            'value' => '/about?lang=en'
                        ]
                    ]
                ],
                'affected_sources' => ['page:home', 'footer'],
                'scanned' => [
                    'pages' => ['404', 'guides/getting-started', 'home'],
                    'menu' => true,
                    'footer' => true,
                    'components' => ['menu-link', '...']
                ],
                'recommendation' => 'Remove or update lang-specific content before removing the languages down to one with deleteLang, or these links may break.'
            ]
        ],
        'error_responses' => [
        ],
        'notes' => 'Reports each language marker once using its most specific pattern name. A root-relative path counts when its first segment is a language of the site. A source is named page:<route>, component:<name>, menu or footer; a page reads by its route, nested and parameter routes included. Returns "clean" status if no multilingual content found, with findings_by_source empty. Useful to audit before deleteLang removes the second language of two: the site then has one language, and its addresses lose their language segment (/en/x becomes /x).'
    ],
    
    'addLang' => [
        'description' => 'Adds a language to the project, from the installation\'s language list. Adding the second language makes the site multilingual: each page then has an address per language.',
        'method' => $__help_methods['addLang'],
        'parameters' => [
            'code' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'The language to add. "lang" and "language" are accepted as other spellings; the first present wins, in the order code, lang, language. One of the three is required.',
                'example' => 'es',
                'validation' => 'A code in the installation\'s language list (getLanguageList returns it), and not already one of the project\'s languages',
                'alias' => 'lang'
            ],
            'language' => ['required' => 'conditional', 'type' => 'string', 'description' => 'An alternative spelling of code, required when code and lang are absent.']
        ],
        'example_post' => 'POST /management/p/<projectId>/addLang with body: {"code": "es"} [HTTP 201 operation.success]',
        'success_response' => [
            'status' => 201,
            'code' => 'operation.success',
            'message' => 'Language added successfully',
            'data' => [
                'code' => 'es',
                'name' => 'Español',
                'config_updated' => true,
                'translation_file' => 'translate/es.json',
                'copied_from' => 'en',
                'multilingual_enabled' => true,
                'sync' => [
                    'direction' => 'default.json → en.json',
                    'keys_added' => 42,
                    'keys_replaced' => 0
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing code/lang parameter',
            '400.validation.invalid_format' => 'The code is not a string. Or, adding the second language, a key is a word in default.json and a group of words in the default language\'s file (or the reverse): nothing is changed; the message is the clash\'s words, errors[] and data.collisions name each clash.',
            '400.validation.unsupported_language' => 'The code is not in the installation\'s language list (getLanguageList returns it)',
            '409.conflict.duplicate' => 'Language already exists',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'Failed to update config or create translation file, or, adding the second language, a word file that cannot be read as a JSON object (the message names it); what the command wrote is put back',
            '500.file.not_found' => 'Configuration file not found.',
            '500.server.internal_error' => 'Failed to parse configuration file.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'A project with two or more languages is multilingual: the switch is the language count, and nothing else is stored. Adding the second language makes a one-language site multilingual: each page then has an address per language (/en/x, /fr/x), and /x still shows the default language. Its words cross first, through the shared translation writer: the words of default.json, which every page read until then, go into the default language\'s file, replacing a different word there (the words the site showed win) and keeping the keys only that file holds; sync reports it (keys_added where the file had no word, keys_replaced where it had another). A key that is a word in one file and a group of words in the other refuses the addition with nothing changed. Then, as for every language added, the new language\'s file is a copy of the default language\'s. Updates config.php. A failure after the first write puts back everything the command wrote. The language\'s name is not stored: it comes from the installation\'s language list wherever it is shown, and data.name carries it. translation_file is relative to the project.'
    ],
    
    'deleteLang' => [
        'description' => 'Deletes one of the project\'s languages and its translation file. Removing down to one language makes the site one-language: its addresses lose their language.',
        'method' => $__help_methods['deleteLang'],
        'parameters' => [
            'code' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The language to delete',
                'example' => 'es',
                'validation' => 'One of the project\'s languages (getLangList returns them); not the default language, and not the last one'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteLang with body: {"code": "es"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Language removed successfully',
            'data' => [
                'code' => 'es',
                'config_updated' => true,
                'translation_file_deleted' => true,
                'remaining_languages' => ['en', 'fr'],
                'multilingual_enabled' => true
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing code parameter',
            '400.validation.invalid_format' => 'code is not a string, or it is the default or the last language. Or, removing down to one language, a key is a word in the default language\'s file and a group of words in default.json (or the reverse): nothing is changed; the message is the clash\'s words, errors[] and data.collisions name each clash.',
            '404.route.not_found' => 'The language is not one of the project\'s',
            '500.server.file_write_failed' => 'Failed to update config or delete the translation file, or, removing down to one language, a word file that cannot be read as a JSON object (the message names it); what the command wrote is put back',
            '500.server.internal_error' => 'Failed to parse configuration file.'
        ],
        'notes' => 'A project with two or more languages is multilingual: the switch is the language count, and nothing else is stored. Removing down to one language makes the site one-language: its addresses lose their language segment (/en/x becomes /x, and an old /en/… link stops working; checkStructureMulti lists the site\'s own links that name a language), and its pages read default.json. Its words cross first, through the shared translation writer: the default language\'s words, which its pages showed until then, go into default.json, replacing a different word there (the words the site showed win) and keeping the keys only default.json holds; data.sync reports it (keys_added, keys_replaced). A key that is a word in one file and a group of words in the other refuses the removal with nothing changed. The language\'s file is then deleted and config.php written last; a failure puts back everything the command wrote. Cannot delete the default language (setDefaultLang moves it first) or the last remaining one. A language the installation\'s list no longer holds can still be deleted. Only removes content: never refused by the size cap or the storage quota, the words it carries included.'
    ],

    'cleanOrphanTranslations' => [
        'description' => 'Deletes translation files for languages no longer declared in LANGUAGES_SUPPORTED. Preserves default.json. Used by fresh-start to keep disk in sync with config.',
        'method' => $__help_methods['cleanOrphanTranslations'],
        'destructive' => true,
        'parameters' => [
            'dry_run' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'If true, list orphans that WOULD be deleted without actually deleting them',
                'example' => 'true',
                'default' => false
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/cleanOrphanTranslations with body: {} [HTTP 200 operation.success]',
        'example_dry_run' => 'DELETE /management/p/<projectId>/cleanOrphanTranslations with body: {"dry_run": true} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Deleted N orphan translation file(s)',
            'data' => [
                'cleaned' => ['fr'],
                'kept' => ['default', 'en'],
                'orphans_found' => 1,
                'dry_run' => false,
                'project' => 'test'
            ],
            'note' => '200 operation.partial_success: Some files could not be deleted (errors array lists the failures); the rest succeeded.'
        ],
        'error_responses' => [
            '400.validation.invalid_type' => 'dry_run says neither yes nor no. Nothing is deleted.',
            '500.server.internal_error' => 'PROJECT_PATH or CONFIG not loaded, or glob failure'
        ],
        'notes' => 'Orphan = a `<lang>.json` file present on disk whose base name is NOT in CONFIG[LANGUAGES_SUPPORTED] (excluding default.json, which is always preserved). Safe to run on any project; idempotent (running twice is a no-op).'
    ],

    'setDefaultLang' => [
        'description' => 'Sets the site\'s default language. On a multilingual site it must be one of the project\'s languages; on a one-language site it changes the site\'s one language.',
        'method' => $__help_methods['setDefaultLang'],
        'parameters' => [
            'lang' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The language to make the default',
                'example' => 'fr',
                'validation' => 'On a multilingual site, one of the project\'s languages (getLangList returns them); on a one-language site, a code in the installation\'s language list (getLanguageList returns it). Upper case is lowered first'
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/setDefaultLang with body: {"lang": "fr"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Default language updated successfully',
            'data' => [
                'new_default' => ['code' => 'fr', 'name' => 'Français'],
                'previous_default' => ['code' => 'en', 'name' => 'English'],
                'config_updated' => true,
                'multilingual_enabled' => true,
                'languages' => ['en', 'fr']
            ],
            'note' => '200 operation.no_change: Language is already the default.'
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing lang parameter',
            '400.validation.invalid_format' => 'lang is not a string',
            '400.validation.unsupported_language' => 'On a one-language site: the code is not in the installation\'s language list (getLanguageList returns it)',
            '404.not_found.language' => 'On a multilingual site: the language is not one of the project\'s',
            '409.conflict.duplicate' => 'On a one-language site: a word file for the new code is already on disk, one no language of the project reads (cleanOrphanTranslations removes it). Nothing was changed.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'Failed to update config file, or to rename the language\'s translation file; what the command wrote is put back',
            '500.file.not_found' => 'Configuration file not found.',
            '500.server.internal_error' => 'Failed to parse configuration file.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'On a multilingual site (two or more languages) the language must first be added using addLang; this changes LANGUAGE_DEFAULT alone: an address with no language in it shows the site in that language, and a language added later starts as a copy of its words. On a one-language site it changes the site\'s one language: LANGUAGES_SUPPORTED becomes the new code alone and LANGUAGE_DEFAULT the same; the site\'s words (default.json, the file its pages read) and its addresses stay as they are, the old language\'s word file is renamed to the new code (data.translation_file_renamed, null when there was none), and data.languages lists the languages after.'
    ],
    
    'getTranslationKeys' => [
        'description' => 'Lists the translation keys the site uses, by source. Optionally includes translation status per key.',
        'method' => $__help_methods['getTranslationKeys'],
        'url_structure' => '/management/p/<projectId>/getTranslationKeys/{lang?}',
        'parameters' => [
            '{lang}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The language to check translation status in (URL segment). If provided, returns translated/untranslated status for each key',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them), or the literal "default" — the mono-language translation file'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getTranslationKeys (keys only) [HTTP 200 operation.success] or GET /management/p/<projectId>/getTranslationKeys/fr (with translation status) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translation keys extracted successfully',
            'data' => [
                'keys_by_source' => [
                    'home' => ['home.title', 'home.welcomeMessage', 'page.titles.home'],
                    'menu' => ['menu.home', 'menu.about'],
                    'footer' => ['footer.privacy', 'footer.terms'],
                    'component:card' => ['card.more'],
                    'site:media' => ['alt.team_photo_jpg']
                ],
                'all_keys' => ['home.title', 'home.welcomeMessage', 'menu.home', '...'],
                'total_keys' => 15,
                'scanned_files' => [
                    'pages' => ['home', 'privacy', 'terms'],
                    'menu' => true,
                    'footer' => true
                ],
                'keys_status' => '(only with lang parameter) [{"key": "home.title", "translated": true}, ...]',
                'language' => '(only with lang parameter) "en"',
                'translated_count' => '(only with lang parameter) 12',
                'untranslated_count' => '(only with lang parameter) 3',
                'coverage_percent' => '(only with lang parameter) 80.0'
            ]
        ],
        'error_responses' => [
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '400.validation.invalid_length' => 'Language code must not exceed 10 characters.',
            '400.validation.invalid_type' => 'The language parameter must be a string.'
        ],
        'notes' => 'The keys the site uses are one answer that getTranslationKeys, getUnusedTranslationKeys, validateTranslations and analyzeTranslations share, and deleteNode reads: each page (a page in a folder and a special page such as 404 included) with its title (page.titles.<route>), its description (page.descriptions.<route>) and its page events; the menu; the footer; each component; the consent layer once generated; a text of a structure (never a __RAW__ text nor an unfilled slot); a translated attribute (alt, placeholder, title, aria-label, aria-placeholder, aria-description) holding a key; a component\'s data where it lands in a text or a translated attribute, its enum\'s chosen option included; a call argument that is looked up (an event attribute\'s or a page event\'s); an API\'s count sentences; the key each picture\'s description holds in Media; the site\'s name in link previews (site.name); the Storage and Privacy registries\' words. A key is needed in every language where a visitor sees it; a page\'s description, the site\'s name, a call argument that falls back to its own text, a component\'s own words and its enum\'s other options, and the registries\' words are optional: used where a language holds them, never missing. keys_by_source names a page by its route (a page routed menu or footer shares that entry), menu, footer, a component as component:<name>, and the site\'s own sources as site:consent, site:media, site:api, site:link-previews, site:storage and site:privacy; a site: source is listed when it holds a used key. all_keys and keys_by_source hold every needed key and each optional one the language asked holds, or any of the project\'s languages when none is asked. When language is provided, also checks if each key has a non-empty translation (empty string = untranslated).'
    ],
    
    'validateTranslations' => [
        'description' => 'Validates translation completeness by comparing required keys with existing translations',
        'method' => $__help_methods['validateTranslations'],
        'url_structure' => '/management/p/<projectId>/validateTranslations/{lang?}',
        'parameters' => [
            '{lang}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The language to validate (URL segment). If omitted, validates all the project\'s languages',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them), or the literal "default" — the mono-language translation file'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/validateTranslations (all languages) [HTTP 200 operation.success] or GET /management/p/<projectId>/validateTranslations/fr (specific) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translation validation complete',
            'data' => [
                'validation_results' => [
                    'en' => [
                        'file_exists' => true,
                        'file_valid' => true,
                        'required_keys' => 15,
                        'missing_keys' => [],
                        'total_missing' => 0,
                        'coverage_percent' => 100
                    ],
                    'fr' => [
                        'file_exists' => true,
                        'file_valid' => true,
                        'required_keys' => 15,
                        'missing_keys' => ['menu.newpage', 'footer.copyright'],
                        'total_missing' => 2,
                        'coverage_percent' => 86.67
                    ]
                ],
                'total_required_keys' => 15,
                'languages_validated' => ['en', 'fr']
            ]
        ],
        'error_responses' => [
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '400.validation.invalid_length' => 'Language code must not exceed 10 characters.',
            '400.validation.invalid_type' => 'The language parameter must be a string.'
        ],
        'notes' => 'Compares the keys the site needs in every language (the answer getTranslationKeys gives, its notes say what counts) with actual translation files: a key is missing where a file gives it no word a page shows (absent, empty, or a group). Shows missing keys per language and coverage percentage. Use this to identify incomplete translations before deployment. Every page\'s title (page.titles.<route>, a nested route\'s and a special page\'s included), every translated attribute, the consent layer and the key each picture\'s description holds in Media are required; a page\'s description, the site\'s name, a call argument that falls back to its own text and the Storage and Privacy registries\' words are optional and never missing.'
    ],
    
    'getUnusedTranslationKeys' => [
        'description' => 'Finds translation keys that exist in translation files but that nothing on the site uses',
        'method' => $__help_methods['getUnusedTranslationKeys'],
        'url_structure' => '/management/p/<projectId>/getUnusedTranslationKeys/{lang?}',
        'parameters' => [
            '{lang}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The language to check (URL segment). If omitted, checks all the project\'s languages',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them), or the literal "default" — the mono-language translation file'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getUnusedTranslationKeys [HTTP 200 operation.success] or GET /management/p/<projectId>/getUnusedTranslationKeys/en [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Found X unused translation key(s)',
            'data' => [
                'results' => [
                    'en' => [
                        'file_exists' => true,
                        'file_valid' => true,
                        'total_translation_keys' => 50,
                        'total_used_keys' => 48,
                        'unused_keys' => ['old.key', 'deprecated.section'],
                        'total_unused' => 2,
                        'usage_percent' => 96
                    ]
                ],
                'total_unused_across_languages' => 2,
                'used_keys_in_structures' => ['home.title', 'menu.home'],
                'total_used_keys' => 48,
                'recommendation' => 'Consider removing unused keys with deleteTranslationKeys command'
            ]
        ],
        'error_responses' => [
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '400.validation.invalid_length' => 'Language code must not exceed 10 characters.',
            '400.validation.invalid_type' => 'The language parameter must be a string.'
        ],
        'notes' => 'Identifies orphaned translations: a key a translation file holds that the site does not use, by the answer getTranslationKeys gives (its notes say what counts: pages, the menu, the footer, components, the consent layer, page titles and descriptions, translated attributes, call arguments, an API\'s sentences, the keys pictures\' descriptions hold in Media, the site\'s name and the Storage and Privacy registries\' words). An optional key counts as used in a language that holds it. Useful for cleaning up after refactoring. Use deleteTranslationKeys to remove identified unused keys. used_keys_in_structures lists every key the site uses in the languages checked.'
    ],
    
    'analyzeTranslations' => [
        'description' => 'Complete translation health check - finds both missing AND unused keys',
        'method' => $__help_methods['analyzeTranslations'],
        'url_structure' => '/management/p/<projectId>/analyzeTranslations/{lang?}',
        'parameters' => [
            '{lang}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The language to analyze (URL segment). If omitted, analyzes all the project\'s languages',
                'example' => 'en',
                'validation' => 'One of the project\'s languages (getLangList returns them); not the literal "default"'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/analyzeTranslations [HTTP 200 operation.success] or GET /management/p/<projectId>/analyzeTranslations/fr [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translation analysis complete',
            'data' => [
                'summary' => [
                    'total_required_keys' => 15,
                    'total_missing_across_languages' => 2,
                    'total_unused_across_languages' => 5,
                    'languages_analyzed' => 1,
                    'health_status' => 'needs_attention'
                ],
                'analysis' => [
                    'en' => [
                        'status' => 'healthy|has_unused|incomplete|needs_attention',
                        'total_translation_keys' => 16,
                        'total_required_keys' => 15,
                        'missing_keys' => [],
                        'total_missing' => 0,
                        'unused_keys' => ['old.key'],
                        'total_unused' => 1,
                        'coverage_percent' => 100,
                        'efficiency_percent' => 98
                    ]
                ],
                'required_keys' => ['home.title', 'menu.home'],
                'recommendations' => ['Add missing translations...', 'Clean up unused keys...']
            ]
        ],
        'error_responses' => [
            '400.validation.unsupported_language' => 'The language is not one of the project\'s; errors[0].allowed lists what it takes',
            '400.validation.invalid_length' => 'Language code must not exceed 10 characters.',
            '400.validation.invalid_type' => 'The language parameter must be a string.'
        ],
        'notes' => 'Combines validateTranslations + getUnusedTranslationKeys in one call, on the same answer of which keys the site uses (getTranslationKeys\' notes say what counts): required_keys are the keys needed in every language. Returns health status: healthy, has_unused, incomplete, needs_attention, or critical. Ideal for CI/CD pipelines and dashboard views.'
    ],
    
    'uploadMedia' => [
        'description' => 'Uploads a file to the `assets/` folder with validation and automatic naming. Category is auto-detected from file extension. Send a multipart file, an HTTPS URL, or the name of a photo QuickSite ships for its site templates. A category\'s folder the project lacks (a copy that kept no empty folder) is made, as the project made its folders.',
        'method' => $__help_methods['uploadMedia'],
        'content_type' => 'multipart/form-data or application/json',
        'parameters' => [
            'file' => [
                'required' => 'conditional',
                'type' => 'file',
                'description' => 'File to upload (in multipart form data). Takes priority over url.',
                'validation' => 'See size and type limits below'
            ],
            'url' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'HTTPS URL to download the file from. Used if no file is uploaded. Each HTTPS transfer has a 30-second limit, including each redirect hop. The address\'s certificate is always checked: against the list php.ini names (curl.cainfo, else openssl.cafile), else the system\'s own.',
                'example' => 'https://example.com/image.png',
                'validation' => 'Must be HTTPS. Max 2048 characters.'
            ],
            'templatePhoto' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'The file name of a photo QuickSite ships for its site templates, in <secure>/admin/workflows/templates/photos/. It is copied from that folder, with no network, then checked as any upload. A site template\'s run sends it. Not with file or url. When the project\'s images already hold the same photo under that name, nothing is added (200, reused: true). For SVG, the stored file is compared with the sanitized shipped SVG.',
                'example' => 'trades-job.webp',
                'validation' => 'A file name only: lowercase letters, digits and hyphens, then .webp, .jpg, .jpeg, .png, .avif or .svg. Max 100 characters. A file of that folder.'
            ],
            'description' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Description of the media file for AI context',
                'example' => 'Main company logo',
                'validation' => 'Max 500 characters',
                'ui_type' => 'textarea'
            ],
            'alt' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Alt text for images (accessibility)',
                'example' => 'Company logo',
                'validation' => 'Max 250 characters',
                'ui_type' => 'text'
            ]
        ],
        'size_limits' => [
            'images' => '5MB',
            'font' => '2MB',
            'audio' => '10MB',
            'videos' => '50MB',
            'note' => 'QuickSite\'s own ceilings. A file upload must also fit the server\'s post_max_size and upload_max_filesize, so the lowest of the three binds.'
        ],
        'allowed_types' => [
            'images' => 'jpg, jpeg, png, gif, webp, svg, ico, avif, bmp',
            'font' => 'ttf, otf, woff, woff2, eot',
            'audio' => 'mp3, wav, ogg',
            'videos' => 'mp4, webm, ogv',
            'note' => 'The shipped extensions. An operator can replace a category\'s list in <secure>/management/config/import-policy.php.'
        ],
        'example_post' => 'POST /management/p/<projectId>/uploadMedia (multipart/form-data, the file in the field "file") [HTTP 201 operation.success] or POST /management/p/<projectId>/uploadMedia with body: {"url": "https://example.com/photo.jpg"} [HTTP 201 operation.success] or {"templatePhoto": "trades-job.webp"} [HTTP 201 operation.success]',
        'success_response' => [
            'status' => 201,
            'code' => 'operation.success',
            'message' => 'File uploaded successfully',
            'data' => [
                'filename' => 'logo.png',
                'category' => 'images',
                'path' => '/assets/images/logo.png',
                'size' => 45678,
                'mime_type' => 'image/png',
                'dimensions' => '(when detected; omitted for SVG) 400x120',
                'cleaned' => '(only when an SVG lost something as it was cleaned: an element or an attribute QuickSite does not keep) true'
            ]
        ],
        'error_responses' => [
            '400.media.upload_failed' => 'File upload error',
            '400.media.url_download_failed' => 'URL download failed (invalid URL, SSRF blocked, HTTP error, or the certificate refused or not checkable - the message says which, and names curl.cainfo when the check could not be made)',
            '400.media.file_too_large' => 'File exceeds size limit',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '400.media.invalid_upload' => 'File was not uploaded via HTTP POST.',
            '400.validation.forbidden_extension' => 'Executable file types are not allowed.',
            '400.validation.conflict' => 'templatePhoto was sent with file or url: send one file source.',
            '404.media.template_photo_not_found' => 'No photo of that name is shipped for the site templates.',
            '400.validation.invalid_extension' => 'The file extension — on the uploaded file or on the url — is not one this install recognises, so the media category cannot be determined.',
            '400.validation.invalid_file' => 'Invalid or missing filename. Could not determine filename from URL. URL must point to a file with a recognized extension. Invalid filename provided. File must have a valid extension. Could not determine file type. Filename cannot be empty. An SVG cannot be cleaned: it does not read as XML, it uses entities its own DTD defines (some older drawing programs write them: save it again as plain SVG), or nothing of it may be kept.',
            '400.validation.invalid_format' => 'Filename contains only invalid characters. The templatePhoto parameter must name a shipped .webp, .jpg, .jpeg, .png, .avif or .svg file.',
            '400.validation.invalid_length' => 'The description parameter must not exceed 500 characters. The alt parameter must not exceed 250 characters. URL must not exceed 2048 characters. Filename must not exceed 100 characters. Filename with uniqueness counter exceeds 100 characters. Please use a shorter filename.',
            '400.validation.invalid_mime_type' => 'File type not allowed for category.',
            '400.validation.invalid_type' => 'The description parameter must be a string. The alt parameter must be a string. The url parameter must be a string. The templatePhoto parameter must be a string.',
            '400.validation.missing_field' => 'No file source provided. Upload a file, or provide a url or a templatePhoto parameter.',
            '413.request.body_too_large' => 'The request body exceeded what this server accepts, so PHP discarded it before the command could read it.',
            '429.quota.rate_limited' => 'Too many uploads in the current period (upload_rate), or a window of the write rate is used up (see limits.write_rate in the overview). Both carry retry_after (seconds) and a message stating the limit in force; the write rate also names its window and sends Retry-After.',
            '500.server.directory_create_failed' => 'The folder of the resolved category was missing and could not be made in the project\'s public folder. The category is named in the message; nothing is kept.',
            '500.server.file_corrupted' => 'File upload failed: size mismatch (possible corruption).',
            '500.server.file_move_failed' => 'Failed to move file to destination.',
            '500.server.file_verification_failed' => 'File upload failed: file not found after move.',
            '500.server.permission_denied' => 'Target directory is not writable.',
            '500.server.too_many_duplicates' => 'Unable to generate unique filename after 1000 attempts.',
            '500.server.file_write_failed' => 'The file could not be added to the media list (where its description, alt text and star are kept), so it was not kept. data: filename and category. Or a template photo could not be copied for the upload.',
            '500.server.missing_extension' => 'PHP has no DOM extension on this server, which cleaning a drawing (.svg) needs, and the file is one. data names the extension. Nothing was kept. The drawing itself may be sound.',
            '507.quota.storage_exceeded' => 'Storing this file would take the owner over their configured storage quota. Charged to the project owner, so the refusal is generic when the caller is not that owner.'
        ],
        'notes' => 'Category is auto-detected from file extension (no category parameter needed). Validates MIME type (actual content, not just extension). Sanitizes filename. Auto-renames if file exists (adds _1, _2, etc.). If server MIME detection misses a .svg file, it is accepted as image/svg+xml when it parses as XML with an svg root in the SVG namespace. Every file stored as .svg is sanitized, template photos included, and refused when it cannot be; an SVG sent under another image\'s name is sanitized too. URL downloads require HTTPS and block private IPs. A template photo (.webp, .jpg, .jpeg, .png, .avif or .svg) is read from <secure>/admin/workflows/templates/photos/ alone and is never fetched. One of file, url or templatePhoto must be provided. A file the media list cannot record is not kept (500 server.file_write_failed).'
    ],
    
    'deleteMedia' => [
        'description' => 'Deletes one or more files from the `assets/` folder. Category is auto-detected from file extension. Supports single or batch deletion.',
        'method' => $__help_methods['deleteMedia'],
        'parameters' => [
            'filename' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Required in single-file mode. When filenames is also sent, the batch takes precedence.',
                'example' => 'logo.png',
                'validation' => 'Must exist in auto-detected category folder'
            ],
            'filenames' => [
                'required' => 'conditional',
                'type' => 'array',
                'description' => 'Required in batch mode. Send a nonempty array of at most 50 filenames.',
                'example' => '["logo.png", "banner.jpg", "icon.svg"]',
                'validation' => 'Each filename validated individually'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteMedia with body: {"filename": "logo.png"} [HTTP 200 operation.success]',
        'example_batch' => 'DELETE /management/p/<projectId>/deleteMedia with body: {"filenames": ["logo.png", "banner.png"]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'File deleted successfully',
            'data' => [
                'filename' => 'logo.png',
                'category' => 'images'
            ],
            'note' => '207 operation.partial_success: Batch mode: some files were deleted and some not. data.failed names those that stayed, each with its error, and errors lists them; the deletions that did happen stay.'
        ],
        'error_responses' => [
            '400.validation.invalid_params' => 'Both filename and filenames provided',
            '404.media.not_found' => 'Single mode: file not found. In batch mode a missing file is listed in data.failed.',
            '400.operation.failed' => 'Batch mode: no file was deleted and at least one failure came from the requested filename. data.failed lists each with its error.',
            '500.server.file_delete_failed' => 'The server could not delete the file, or failed to delete every file in the batch. A batch lists each in data.failed.',
            '400.validation.invalid_length' => 'Maximum 50 files per batch delete request.',
            '400.validation.invalid_type' => 'The filenames parameter must be an array of strings: one entry that is no string refuses the whole list, before any file is deleted, and errors[0].field names it (filenames[2]). The filename parameter must be a string.',
            '400.validation.invalid_value' => 'The filenames array must not be empty.',
            '400.validation.missing_field' => 'Neither filename nor filenames was supplied (single delete needs filename; bulk delete needs filenames).',
            '500.server.file_write_failed' => 'The file was deleted (batch: every file in data.deleted), but the media list or the project\'s favicon setting could not be saved, so it still names it. data is the success answer\'s, filename and category (batch: deleted, failed, total_deleted, total_failed), and not_saved: media_list, favicon or both.',
            '400.validation.invalid_format' => 'The filename fails the check (path characters, or a name the media file rules refuse), or its extension is not one this install recognises. The message says which; data names the filename.'
        ],
        'notes' => 'Category is auto-detected from file extension. Supports batch deletion with filenames array (max 50). In batch mode data holds deleted, failed, total_deleted and total_failed. A batch that deleted every file answers 200, one that deleted only some answers 207 operation.partial_success, and one that deleted none answers 500 server.file_delete_failed if every file failed at deletion or 400 otherwise, with data.failed in either case. The media list (a file\'s description, alt text and star) is saved only when it has an entry for a deleted file, and the favicon setting is cleared when it names a deleted image; when either write fails, the files stay deleted and the answer is 500 server.file_write_failed, its not_saved naming which.'
    ],
    
    'listMedia' => [
        'description' => 'Lists all files in the `assets/` folder, optionally filtered by category',
        'method' => $__help_methods['listMedia'],
        'url_structure' => '/management/p/<projectId>/listMedia/{category?}',
        'parameters' => [
            '{category}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Filter by category (URL segment, optional)',
                'example' => 'images',
                'validation' => 'If provided, must be one of: images, font, audio, videos'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/listMedia (all) [HTTP 200 operation.success] or GET /management/p/<projectId>/listMedia/images (filtered) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Media files retrieved for category images',
            'data' => [
                'media' => [
                    'images' => [
                        [
                            'filename' => 'logo.png',
                            'size' => 45678,
                            'modified' => '2025-12-03 10:30:15',
                            'path' => '/assets/images/logo.png',
                            'dimensions' => '400x120',
                            'width' => 400,
                            'height' => 120,
                            'mime_type' => 'image/png',
                            'uploaded' => '2025-12-03T10:30:15+00:00'
                        ],
                        [
                            'filename' => 'banner.jpg',
                            'size' => 123456,
                            'modified' => '2025-12-02 14:22:10',
                            'path' => '/assets/images/banner.jpg'
                        ]
                    ]
                ],
                'favicon' => 'logo.png',
                'favicon_path' => '/assets/images/logo.png',
                'total_categories' => 1,
                'total_files' => 2
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_length' => 'The category parameter is longer than the longest configured category name.',
            '400.validation.invalid_type' => 'The category parameter must be a string.',
            '400.validation.invalid_value' => 'The category is not one of the configured media categories. The allowed set is echoed in errors[].allowed.'
        ],
        'notes' => 'Returns files sorted alphabetically. Excludes index.php files. Shows size in bytes and last modified timestamp. Includes metadata (description, alt, dimensions) when available. Also reports the site favicon: `favicon` is the bare filename when the pointer names a media file in this project (so a caller can match it against a listed file), and null otherwise; `favicon_path` is the raw stored value, which may be an absolute URL.'
    ],
    
    'editMedia' => [
        'description' => 'Edit an existing media file: rename it, update its metadata (description, alt text), or both. Category is auto-detected from file extension.',
        'method' => $__help_methods['editMedia'],
        'parameters' => [
            'filename' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Current filename of the media file to edit',
                'example' => 'logo.png',
                'validation' => 'Must exist in auto-detected category folder'
            ],
            'newFilename' => [
                'required' => false,
                'type' => 'string',
                'description' => 'New filename (extension auto-appended if omitted, must match original if provided)',
                'example' => 'company-logo',
                'validation' => 'Max 100 chars, must not already exist'
            ],
            'description' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Description of the media file for AI context. Send empty string to remove.',
                'example' => 'Company logo displayed in header',
                'validation' => 'Max 500 characters',
                'ui_type' => 'textarea'
            ],
            'alt' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Alt text for images (accessibility). Send empty string to remove.',
                'example' => 'Company logo',
                'validation' => 'Max 250 characters',
                'ui_type' => 'text'
            ],
            'starred' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Mark the file as starred/favorite for AI prompt inclusion. Accepts true/false or "true"/"false".',
                'example' => true
            ]
        ],
        'example_request' => 'POST /management/p/<projectId>/editMedia with body: {"filename": "old-logo.png", "newFilename": "company-logo", "description": "Main company logo", "alt": "Company logo"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Media file updated: filename, description, alt',
            'data' => [
                'category' => 'images',
                'filename' => 'company-logo.png',
                'path' => '/assets/images/company-logo.png',
                'updated_fields' => ['filename', 'description', 'alt'],
                'oldFilename' => 'old-logo.png',
                'metadata' => [
                    'uploaded' => '2025-12-03T10:30:15+00:00',
                    'mime_type' => 'image/png',
                    'size' => 45678,
                    'width' => 400,
                    'height' => 120,
                    'dimensions' => '400x120',
                    'description' => 'Main company logo',
                    'alt' => 'Company logo',
                    'meta_updated' => '2025-12-04T09:00:00+00:00'
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'Missing filename or no updates specified',
            '400.validation.invalid_type' => 'Parameter must be a string',
            '400.validation.invalid_extension' => 'Unrecognized file extension',
            '400.validation.invalid_value' => 'Extension mismatch or same name',
            '400.validation.invalid_format' => 'Invalid filename format or path traversal',
            '400.validation.invalid_length' => 'Filename, description, or alt text too long',
            '404.media.not_found' => 'Media file not found',
            '409.media.already_exists' => 'Target filename already exists',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.media.rename_failed' => 'File system rename failed',
            '500.server.file_write_failed' => 'The media list could not be saved, or the image renamed is the favicon and the project\'s favicon setting could not follow it: the edit is taken back whole and the file keeps its name. data: filename and category. When the rename itself cannot be taken back, the message says so and data.filename is the new name.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Category is auto-detected from file extension. At least one of newFilename, description, alt, or starred must be provided. If newFilename omits the extension, the original extension is auto-appended. If an extension is provided, it must match the original. Metadata is preserved when renaming. Send empty string for description/alt to remove that field. Starred media files are included in AI workflow prompts when the user enables the option. Renaming the favicon image moves the favicon setting with it; an edit whose media list or favicon setting cannot be saved changes nothing (500 server.file_write_failed).'
    ],
    
    'getStyles' => [
        'description' => 'Retrieves the content of the main SCSS/CSS file',
        'method' => $__help_methods['getStyles'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getStyles [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Style file retrieved successfully',
            'data' => [
                'content' => '/* CSS content here */',
                'file' => 'public/style/style.css',
                'size' => 12345,
                'modified' => '2025-12-03 10:30:15'
            ]
        ],
        'error_responses' => [
            '404.file.not_found' => 'Style file not found',
            '500.server.file_write_failed' => 'Failed to read style file'
        ],
        'notes' => 'Returns the complete content of style.css. Use this to retrieve current styles before editing.'
    ],
    
    'editStyles' => [
        'description' => 'Updates the content of the main SCSS/CSS file',
        'method' => $__help_methods['editStyles'],
        'parameters' => [
            'content' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Complete CSS/SCSS content (replaces existing file). An empty content empties the stylesheet. Can use "css" as alias.',
                'example' => 'body { margin: 0; }',
                'validation' => 'A string of at most 512 KB that passes the stylesheet scan (see notes); empty is accepted',
                'alias' => 'css'
            ],
            'preservePalette' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Keep the current light and dark palette when the submitted stylesheet is nonempty and contains no variables in either theme scope.',
                'default' => true,
                'example' => false
            ]
        ],
        'example_put' => 'PUT /management/p/<projectId>/editStyles with body: {"content": "body { margin: 0; }"} [HTTP 200 operation.success] or {"css": "body { margin: 0; }"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Style file updated successfully',
            'data' => [
                'file' => 'public/style/style.css',
                'project_file' => 'public/style/style.css',
                'new_size' => 1234,
                'old_size' => 1200,
                'palette_preserved' => true,
                'backup_content' => '/* old content */',
                'modified' => '2025-12-03 10:35:20'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing content parameter',
            '400.validation.invalid_format' => 'The content fails the stylesheet scan (see notes); errors[0].pattern names what was found',
            '404.file.not_found' => 'Style file not found',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'Failed to read or write style file',
            '400.validation.invalid_type' => 'The content parameter must be a string.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'A nonempty stylesheet without variables in :root or [data-theme="dark"] keeps the current palette, including variables written by setRootVariables, by default. Variables in either scope make the submitted palette authoritative. Set preservePalette to false for an exact replacement. Empty or whitespace-only content empties the stylesheet. The response includes palette_preserved and backup_content, and the size and scan apply to the stored CSS. Max size: 512 KB. THE STYLESHEET SCAN — run by every command that writes CSS into a stylesheet (editStyles, setStyleRule, setKeyframes, setRootVariables, injectSnippetCss) and by importProject on every .css entry: with comments removed and CSS escapes decoded, the text may not hold a javascript: or vbscript: URL, expression(, behavior: (scroll-behavior is fine), -moz-binding:, a data:text/html URI, an @import of another host or of a scheme (a relative @import is fine), or an HTML script or style tag; and its raw bytes may not open a PHP block (<?php, <?=, or <? followed by whitespace or the end of the text), which an import refuses.'
    ],
    
    // ==========================================================================
    // CSS VARIABLES & RULES MANAGEMENT
    // ==========================================================================
    
    'getRootVariables' => [
        'description' => 'Retrieves all CSS custom properties (variables) defined in the :root selector',
        'method' => $__help_methods['getRootVariables'],
        'parameters' => [
            'themeTarget' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Which theme scope to read. "light" reads :root; "dark" reads the [data-theme="dark"] block.',
                'example' => 'dark',
                'validation' => 'light|dark',
                'default' => 'light'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getRootVariables [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Root variables retrieved successfully',
            'data' => [
                'variables' => [
                    '--color-primary' => '#007bff',
                    '--color-secondary' => '#6c757d',
                    '--spacing-md' => '1rem'
                ],
                'count' => 3,
                'theme_target' => 'light'
            ]
        ],
        'error_responses' => [
            '404.file.not_found' => 'Style file not found',
            '500.server.file_read_failed' => 'Failed to read style file',
            '400.validation.invalid_format' => 'themeTarget must be "light" or "dark".'
        ],
        'notes' => 'Returns all CSS variables from the :root selector, or with themeTarget dark from the [data-theme="dark"] block. A stylesheet with no such block answers an empty variables. Variable names include the -- prefix. Use setRootVariables to modify.'
    ],
    
    'setRootVariables' => [
        'description' => 'Add or update CSS custom properties (variables) in the :root selector',
        'method' => $__help_methods['setRootVariables'],
        'parameters' => [
            'variables' => [
                'required' => true,
                'type' => 'object',
                'description' => 'Object of variable names and values to set/update',
                'example' => '{"--color-primary": "#ff6600", "--new-var": "10px"}',
                'validation' => 'Variable names must start with -- or will be auto-prefixed. A value holds no < > { }, javascript: or expression(; a name holds no { or }; and each declaration as written (--name: value) is a CSS declaration — the name a custom property\'s, every quote, comment and bracket closed; the value may be empty — and passes the stylesheet scan (see editStyles)'
            ],
            'themeTarget' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Which theme scope to write. "light" writes :root; "dark" writes the [data-theme="dark"] block.',
                'example' => 'dark',
                'validation' => 'light|dark',
                'default' => 'light'
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/setRootVariables with body: {"variables": {"--color-primary": "#ff6600"}} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Root variables updated successfully',
            'data' => [
                'added' => [
                    '--new-variable' => 'value'
                ],
                'updated' => [
                    '--color-primary' => '#ff6600'
                ],
                'total_changes' => 2,
                'theme_target' => 'light',
                'current_variables' => [
                    '--color-primary' => '#ff6600',
                    '--new-variable' => 'value'
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing variables parameter',
            '400.validation.invalid_format' => 'variables is not a non-empty object, a variable name or value is not a string, or themeTarget is not "light" or "dark"',
            '400.validation.invalid_type' => 'themeTarget is not a string.',
            '404.file.not_found' => 'Style file not found',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '400.validation.invalid_css' => 'Invalid CSS value detected: a value holds < > { }, javascript: or expression(; a name or value holds { or }; a declaration as written is not a CSS declaration (errors[0].variable names it, errors[0].reason is unclosed_quote, unclosed_comment, unclosed_bracket or not_a_declaration); or a declaration fails the stylesheet scan, answered "Potentially dangerous CSS pattern detected" with errors[0].pattern naming what was found.',
            '500.server.operation_failed' => 'An unexpected failure while writing the variables. The exception message is returned.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Adds new variables or updates existing ones. Each declaration, as it will be written (--name: value), must be a CSS declaration — its name a custom property\'s, every quote, comment and bracket it opens closed — and passes the stylesheet scan every CSS writer runs (see editStyles). Creates the :root block, or the [data-theme="dark"] block, if it does not exist, where a new rule goes (see setStyleRule): before the first top-level @media block, and a new :root before an existing [data-theme="dark"] block, which would otherwise lose to it.'
    ],

    'setThemeMode' => [
        'description' => 'Configures the project\'s dark-mode support: whether theme switching is available at all, which theme a visitor gets by default, and whether the site offers a visitor-facing toggle. All three parameters are optional and only the ones supplied are written.',
        'method' => $__help_methods['setThemeMode'],
        'url_structure' => '/management/p/<projectId>/setThemeMode',
        'parameters' => [
            'enabled' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Whether theme mode is available at all. Writes THEME_MODE_ENABLED.',
                'example' => true,
                'validation' => 'A JSON boolean, or the strings "true" / "false". Any other value — including 1 and 0 — is refused.'
            ],
            'default' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The theme a visitor gets before choosing one. Writes THEME_DEFAULT.',
                'example' => 'dark',
                'validation' => 'Trimmed, then must be exactly "light", "dark" or "system".'
            ],
            'userToggle' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Whether the site renders a visitor-facing theme switch. Writes THEME_USER_TOGGLE_ENABLED.',
                'example' => true,
                'validation' => 'A JSON boolean, or the strings "true" / "false". Any other value — including 1 and 0 — is refused.'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/setThemeMode with body: {"enabled": true, "default": "dark", "userToggle": true} [HTTP 200 operation.success] or {"default": "system"} to change one setting only [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Theme mode updated successfully',
            'data' => [
                'changes' => [
                    'THEME_MODE_ENABLED' => true,
                    'THEME_DEFAULT' => 'dark',
                    'THEME_USER_TOGGLE_ENABLED' => true
                ],
                'current' => [
                    'THEME_MODE_ENABLED' => true,
                    'THEME_DEFAULT' => 'dark',
                    'THEME_USER_TOGGLE_ENABLED' => true
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'None of enabled, default or userToggle was supplied — at least one is needed.',
            '400.validation.invalid_type' => 'enabled or userToggle was neither a boolean nor the string "true"/"false".',
            '400.validation.invalid_format' => 'default was not "light", "dark" or "system".',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.internal_error' => 'The configuration file could not be read back.',
            '500.server.file_write_failed' => 'The updated configuration could not be written.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'data.changes lists only the settings this call wrote; data.current reports all three afterwards, so a partial update still shows the resulting state.'
    ],
    
    'listStyleRules' => [
        'description' => 'Lists all CSS selectors in the stylesheet, organized by global and media query scopes',
        'method' => $__help_methods['listStyleRules'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/listStyleRules [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Style rules listed successfully',
            'data' => [
                'selectors' => [
                    [
                        'selector' => '.btn',
                        'mediaQuery' => null
                    ],
                    [
                        'selector' => '.hero',
                        'mediaQuery' => '(max-width: 768px)'
                    ]
                ],
                'grouped' => [
                    'global' => ['.btn'],
                    'media' => [
                        '(max-width: 768px)' => ['.hero']
                    ]
                ],
                'total_global' => 1,
                'total_media_queries' => 1,
                'total' => 2
            ]
        ],
        'error_responses' => [
            '404.file.not_found' => 'Style file not found',
            '500.server.file_read_failed' => 'Failed to read style file'
        ],
        'notes' => 'Returns overview of all CSS selectors organized by scope. Use getStyleRule to get specific rule details.'
    ],
    
    'getStyleRule' => [
        'description' => 'Get CSS styles for a specific selector, optionally within a media query context',
        'method' => $__help_methods['getStyleRule'],
        'url_structure' => '/management/p/<projectId>/getStyleRule/{selector} or /management/p/<projectId>/getStyleRule/{selector}/{mediaQuery}',
        'path_parameters' => ['selector' => 'twice', 'mediaQuery' => 'twice'],
        'parameters' => [
            '{selector}' => [
                'required' => true,
                'type' => 'string',
                'description' => 'CSS selector (URL-encoded if contains special chars)',
                'example' => '.btn-primary'
            ],
            '{mediaQuery}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Media query context (URL-encoded)',
                'example' => '(max-width: 768px)'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getStyleRule/.btn-primary [HTTP 200 operation.success] or GET /management/p/<projectId>/getStyleRule/.hero/(max-width%3A%20768px) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Style rule retrieved successfully',
            'data' => [
                'selector' => '.btn-primary',
                'styles' => 'background-color: var(--color-secondary); color: white;',
                'mediaQuery' => null
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing selector parameter',
            '404.file.not_found' => 'Style file not found',
            '404.selector.not_found' => 'Selector not found (in specified scope)',
            '500.server.file_read_failed' => 'Failed to read style file.'
        ],
        'notes' => 'URL-encode the selector and the media query. The command decodes them once more after the URL itself is decoded, so a + or a % in them is encoded twice (a + as %252B). Returns styles as raw CSS string. Use listStyleRules to discover available selectors.'
    ],
    
    'setStyleRule' => [
        'description' => 'Add, update, or selectively remove properties from a CSS rule',
        'method' => $__help_methods['setStyleRule'],
        'parameters' => [
            'selector' => [
                'required' => true,
                'type' => 'string',
                'description' => 'CSS selector to add/update',
                'example' => '.my-class'
            ],
            'styles' => [
                'required' => 'conditional',
                'type' => 'string|object',
                'ui_type' => 'textarea',
                'description' => 'CSS declarations, as a string or as an object of property => value. They are merged into the rule: a property sent replaces that property, and the rule\'s other properties stay. Property names compare without case (COLOR replaces color); a custom property (--name) keeps its case. To delete one, list it in removeProperties. Required unless removeProperties lists at least one property.',
                'example' => 'background: #fff; padding: 10px;',
                'validation' => 'Each declaration is property: value, and every quote, comment and bracket it opens is closed. An object\'s values are strings or numbers. The declarations pass the stylesheet scan (see editStyles).'
            ],
            'removeProperties' => [
                'required' => 'conditional',
                'type' => 'array',
                'description' => 'Required when styles is omitted or empty. The array lists property names compared as styles compares them (without case, a custom property with it). If all properties are removed, the entire rule is deleted.',
                'example' => '["margin", "padding", "border"]',
                'validation' => 'An array of strings'
            ],
            'mediaQuery' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Media query context (creates if not exists)',
                'example' => '(max-width: 768px)',
                'validation' => 'Letters, digits and - _ ( ) : , . / < > = + *, with whitespace only between words, and never < directly followed by /. Range syntax and ratios are fine: (width >= 600px), (min-aspect-ratio: 16/9)'
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/setStyleRule with body: {"selector": ".btn-custom", "styles": {"background": "#007bff", "color": "white"}} [HTTP 200 operation.success]',
        'example_remove' => 'PATCH /management/p/<projectId>/setStyleRule with body: {"selector": ".btn-custom", "removeProperties": ["color"]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Style rule added/updated successfully',
            'data' => [
                'action' => 'added|updated|deleted',
                'selector' => '.btn-custom',
                'mediaQuery' => null,
                'styles' => 'background: #007bff; color: white;'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing selector (a selector that is not a string reads as missing), or no styles without a valid nonempty removeProperties list',
            '400.validation.invalid_format' => 'The selector is empty; the styles are empty and removeProperties is not provided; or the styles are not CSS declarations — errors[0].reason is unclosed_quote, unclosed_comment, unclosed_bracket or not_a_declaration',
            '400.validation.invalid_type' => 'styles is neither a string nor an object whose values are strings or numbers, mediaQuery is not a string, or removeProperties is not an array of strings; errors[0].field names it',
            '400.validation.security' => 'The selector, the styles, the media query or the rule as it will be written fails the stylesheet scan (see editStyles) — errors[0].field and errors[0].pattern say where and what — or one of the three holds { or }',
            '400.validation.invalid_media_query' => 'Invalid media query format',
            '404.file.not_found' => 'Style file not found',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'An unexpected failure while writing the rule. The exception message is returned.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'The styles are merged into the rule: a property sent replaces that property, and the rule\'s other properties stay (getStyleRule returns what the rule holds). A property sent replaces every declaration of it, in the place of the first, written as sent; a property not sent keeps all of its declarations, a fallback written twice included. Property names compare without case, as CSS reads them (COLOR: red replaces color: blue); a custom property (--name) keeps its case, as CSS compares those as written. No comment in the rule is dropped: one written before a declaration stays where it is when that declaration is replaced or removed. Use removeProperties to delete properties; if that leaves the rule empty, it is deleted (action: deleted). The styles must be CSS declarations: each declaration is property: value, and every quote, comment and bracket it opens is closed, because one left open reads on into the rules after it. Anything else — a quoted string, "color red", a quote left open — answers 400 invalid_format and nothing is written. The selector, the styles, the media query and the rule as it will be written each pass the stylesheet scan every CSS writer runs (see editStyles). Where a new rule lands: A rule, a variables block or an animation that does not exist yet is written before the first top-level @media block of the stylesheet (and the comments directly above it), so it never overrides a width block; a stylesheet with no @media gets it at the end. A rule that exists is edited where it is. A new @media block whose query names one width (max-width or min-width, in px, rem or em, 1rem = 16px) goes in its order among the width blocks: a max-width before the first with a smaller one (the tablet\'s before the phone\'s), a min-width before the first with a larger one; with neither, after the last width block; with no width block yet, where a new rule goes. A new @media naming no width (print, a motion preference) goes at the end.'
    ],
    
    'deleteStyleRule' => [
        'description' => 'Remove a CSS rule from the stylesheet',
        'method' => $__help_methods['deleteStyleRule'],
        'parameters' => [
            'selector' => [
                'required' => true,
                'type' => 'string',
                'description' => 'CSS selector to delete',
                'example' => '.unused-class'
            ],
            'mediaQuery' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Media query context to delete from. Left out: the rule outside any media query. An empty one is refused.',
                'example' => '(max-width: 768px)'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteStyleRule with body: {"selector": ".unused-class"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Style rule deleted successfully',
            'data' => [
                'selector' => '.unused-class',
                'mediaQuery' => null
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing selector parameter',
            '400.validation.invalid_type' => 'mediaQuery is not a string: nothing is deleted, rather than the rule outside any media query. errors[0].field names it.',
            '404.file.not_found' => 'Style file not found',
            '404.selector.not_found' => 'Selector not found (in specified scope)',
            '400.validation.invalid_format' => 'Selector cannot be empty.',
            '400.validation.invalid_media_query' => 'mediaQuery is empty: it names no media query, and no rule is guessed for it. Leave it out to delete the rule outside any media query.',
            '500.server.operation_failed' => 'An unexpected failure while removing the rule. The exception message is returned.'
        ],
        'notes' => 'Permanently removes the CSS rule. Use getStyleRule first to confirm selector exists. Cannot be undone.'
    ],
    
    'listKeyframes' => [
        'description' => 'Returns every @keyframes animation by name, with how many frames it has and their keys (without their declarations)',
        'method' => $__help_methods['listKeyframes'],
        'url_structure' => '/management/p/<projectId>/listKeyframes',
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/listKeyframes [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Keyframes listed successfully',
            'data' => [
                'keyframes' => [
                    [
                        'name' => 'fadeIn',
                        'frameCount' => 2,
                        'frames' => ['from', 'to']
                    ],
                    [
                        'name' => 'bounce',
                        'frameCount' => 2,
                        'frames' => ['0%, 100%', '50%']
                    ]
                ],
                'count' => 2
            ]
        ],
        'error_responses' => [
            '404.file.not_found' => 'Style file not found',
            '500.server.file_read_failed' => 'Failed to read style file.'
        ],
        'notes' => 'Lightweight alternative to getKeyframes when you only need animation names. Use getKeyframes for full frame content.'
    ],
    
    'getAnimatedSelectors' => [
        'description' => 'Returns every selector with a transition or an animation, each grouped with its :hover, :active and :focus states, and the states that change properties with no transition to animate them',
        'method' => $__help_methods['getAnimatedSelectors'],
        'url_structure' => '/management/p/<projectId>/getAnimatedSelectors',
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getAnimatedSelectors [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Animated selectors retrieved successfully',
            'data' => [
                'transitions' => [
                    [
                        'baseSelector' => '.btn',
                        'selector' => '.btn',
                        'properties' => [
                            'transition' => 'color 0.2s'
                        ],
                        'states' => []
                    ]
                ],
                'animations' => [
                    [
                        'baseSelector' => '.hero-title',
                        'selector' => '.hero-title',
                        'properties' => [
                            'animation' => 'fadeIn 1s'
                        ],
                        'allBaseProperties' => [
                            'animation' => 'fadeIn 1s'
                        ],
                        'states' => [],
                        'isOrphan' => true,
                        'relatedTriggers' => [],
                        'parsed' => [
                            [
                                'name' => 'fadeIn',
                                'duration' => '1s',
                                'timing' => 'ease',
                                'delay' => '0s',
                                'iterationCount' => '1',
                                'direction' => 'normal',
                                'fillMode' => 'none',
                                'playState' => 'running'
                            ]
                        ],
                        'animationName' => 'fadeIn',
                        'hasAnimation' => true
                    ]
                ],
                'triggersWithoutTransition' => [],
                'transitionCount' => 1,
                'animationCount' => 1,
                'triggerOnlyCount' => 0
            ]
        ],
        'error_responses' => [
            '404.file.not_found' => 'Style file not found',
            '500.server.file_read_failed' => 'Failed to read style file.'
        ],
        'notes' => 'Useful for finding which elements use transitions and animations, and which pseudo-states change a property with nothing to animate it (triggersWithoutTransition). Checks both animation and animation-name properties. isOrphan marks a rule with no state of its own that triggers it.'
    ],
    
    'getKeyframes' => [
        'description' => 'Retrieves all @keyframes animations defined in the stylesheet, or a specific one by name',
        'method' => $__help_methods['getKeyframes'],
        'url_structure' => '/management/p/<projectId>/getKeyframes/{name?}',
        'parameters' => [
            '{name}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Animation name to retrieve (URL segment, optional)',
                'example' => 'fadeIn'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getKeyframes (all) [HTTP 200 operation.success] or GET /management/p/<projectId>/getKeyframes/fadeIn (specific) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Keyframes retrieved successfully',
            'data' => [
                'keyframes' => [
                    'fadeIn' => [
                        'from' => 'opacity: 0;',
                        'to' => 'opacity: 1;'
                    ]
                ],
                'count' => 1
            ]
        ],
        'error_responses' => [
            '404.file.not_found' => 'Style file not found',
            '500.server.file_read_failed' => 'Failed to read style file',
            '404.keyframe.not_found' => 'Keyframe animation not found.'
        ],
        'notes' => 'Returns all @keyframes animations, each as an object of frame key => declarations; with {name}, data carries that animation\'s name and frames. A frame key is returned exactly as the stylesheet writes it, trimmed — a decimal (12.5%) or a list (from, to) included — so setKeyframes takes the frames back unchanged. Use setKeyframes to add/update animations.'
    ],
    
    'setKeyframes' => [
        'description' => 'Add or update a @keyframes animation',
        'method' => $__help_methods['setKeyframes'],
        'parameters' => [
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Animation name (alphanumeric, hyphens, underscores)',
                'example' => 'fadeIn'
            ],
            'frames' => [
                'required' => true,
                'type' => 'object',
                'description' => 'Object with frame keys and CSS values',
                'example' => '{"0%, 100%": "transform: scale(1);", "50%": "transform: scale(1.1);"}',
                'validation' => 'A key is a percentage, decimals allowed (12.5%), from or to, or a comma-separated list of them (0%, 100% or from, to), with whitespace only around the commas. A value is a string holding no { or }, whose declarations are property: value with every quote, comment and bracket they open closed, and that passes the stylesheet scan (see editStyles)'
            ],
            'allowOverwrite' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'If true, overwrites an existing animation of the same name. Otherwise an existing name answers 409 keyframe.already_exists.',
                'example' => true,
                'default' => false
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/setKeyframes with body: {"name": "bounce", "frames": {"0%, 100%": "transform: translateY(0);", "50%": "transform: translateY(-20px);"}} [HTTP 200 operation.success]',
        'example_no_overwrite' => 'PATCH /management/p/<projectId>/setKeyframes with body: {"name": "newAnim", "frames": {"from": "opacity: 0;", "to": "opacity: 1;"}, "allowOverwrite": false} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Keyframe animation added/updated successfully',
            'data' => [
                'action' => 'added|updated',
                'name' => 'bounce',
                'frames' => ['0%, 100%', '50%']
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing name or frames parameter (a name that is not a string reads as missing)',
            '400.validation.invalid_format' => 'The name is not a valid animation name (must start with a letter; letters, digits, hyphens, underscores); the frames are not a non-empty object; a frame value is not a string; or a frame is not CSS declarations — errors[0].frame names it and errors[0].reason is unclosed_quote, unclosed_comment, unclosed_bracket or not_a_declaration',
            '400.validation.invalid_frame' => 'Invalid frame key: not a percentage, from or to, nor a comma-separated list of them',
            '400.validation.security' => 'A frame, or the @keyframes block as it will be written, fails the stylesheet scan (see editStyles; errors[0].pattern names what was found), or a frame holds { or }',
            '404.file.not_found' => 'Style file not found',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '409.keyframe.already_exists' => 'Keyframe already exists. Set allowOverwrite: true to replace it.',
            '500.server.operation_failed' => 'An unexpected failure while writing the keyframes. The exception message is returned.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Frame keys: percentages, decimals included (0%, 12.5%, 100%), keywords (from, to), or a comma-separated list mixing them (0%, 100% or from, to). getKeyframes returns every key exactly as the stylesheet writes it, so its frames can be sent back unchanged. An existing animation is replaced only with allowOverwrite:true. A frame\'s value must be CSS declarations: each declaration is property: value, and every quote, comment and bracket it opens is closed. Each frame, and the block as it will be written, pass the stylesheet scan every CSS writer runs (see editStyles). A new animation is written where a new rule goes (see setStyleRule): before the first top-level @media block.'
    ],
    
    'deleteKeyframes' => [
        'description' => 'Remove a @keyframes animation from the stylesheet',
        'method' => $__help_methods['deleteKeyframes'],
        'parameters' => [
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Name of the animation to delete',
                'example' => 'fadeIn'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteKeyframes with body: {"name": "fadeIn"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Keyframe animation deleted successfully',
            'data' => [
                'name' => 'fadeIn'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing name parameter',
            '400.validation.invalid_format' => 'Animation name cannot be empty',
            '404.file.not_found' => 'Style file not found',
            '404.keyframe.not_found' => 'Keyframe animation not found.',
            '500.server.operation_failed' => 'An unexpected failure while removing the keyframes. The exception message is returned.'
        ],
        'notes' => 'Permanently removes the @keyframes animation. Use getKeyframes first to confirm animation exists. Cannot be undone.'
    ],
    
    'help' => [
        'description' => 'Returns documentation for all available commands, or for one. For one command, data is its entry with the category it is granted by (category) and how it is addressed (scope, access, endpoint), each parameter that carries a secret marked secret: true. For all of them, data holds every entry (commands), a list form of them (commandsList), how many (total), how to address the API (base_url, base_url_note), what the dispatcher routes (command_surface, command_categories), and the rules around every command: authentication, cors, limits, usage, note, workflows.',
        'method' => $__help_methods['help'],
        'url_structure' => '/management/help or /management/help/{commandName}',
        'parameters' => [
            '{commandName}' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Specific command to get help for (as URL segment)',
                'example' => 'addRoute'
            ]
        ],
        'example_get' => 'GET /management/help (all commands) [HTTP 200 operation.success] or GET /management/help/addRoute (specific) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'All command documentation retrieved',
            'data' => [
                'commands' => '(one entry per command, by name)',
                'commandsList' => '(the same as a list: name, method, scope, endpoint, description, example)',
                'total' => '(how many entries)',
                'base_url' => '<PUBLIC_FOLDER_SPACE>/management',
                'base_url_note' => '(what that placeholder stands for)',
                'command_surface' => '(routed, documented, undocumented, note)',
                'command_categories' => '(each category\'s scope, access and commands)',
                'authentication' => '(how to sign in and what each request sends)',
                'cors' => '(where the setting lives, and the refusal)',
                'limits' => '(the per-user limits: write_rate, agent_changes, file_caps, removals, storage)',
                'usage' => '(the verbs, read by a person)',
                'paths' => '(how an answer writes a server path, read by a person)',
                'note' => '(how parameters travel, read by a person)',
                'workflows' => '(the usual command sequences, read by a person)'
            ]
        ],
        'error_responses' => [
            '404.route.not_found' => 'Command documentation not found.'
        ]
    ],
    

    'listComponents' => [
        'description' => 'Lists all reusable JSON components with metadata. Shows available slots (placeholders), typed variables, and component dependencies.',
        'method' => $__help_methods['listComponents'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/listComponents [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Components listed successfully',
            'data' => [
                'components' => [
                    [
                        'name' => 'footer-link',
                        'file' => 'footer-link.json',
                        'valid' => true,
                        'structure' => [
                            'tag' => 'a',
                            'params' => [
                                'href' => '{{href}}',
                                'target' => '{{target}}'
                            ],
                            'children' => [
                                [
                                    'textKey' => '{{label}}'
                                ]
                            ]
                        ],
                        'slots' => ['href', 'target', 'label'],
                        'variables' => [
                            [
                                'name' => 'href',
                                'type' => 'param',
                                'paramName' => 'href',
                                'parentTag' => 'a'
                            ],
                            [
                                'name' => 'target',
                                'type' => 'param',
                                'paramName' => 'target',
                                'parentTag' => 'a'
                            ],
                            [
                                'name' => 'label',
                                'type' => 'textKey'
                            ]
                        ],
                        'uses_components' => [],
                        'size' => 256,
                        'modified' => '2025-01-15 10:30:00'
                    ]
                ],
                'count' => 3,
                'directory' => '<secure>/projects/<projectId>/templates/model/json/components/',
                'removal_order' => ['footer-link', 'menu-link', 'img-dynamic']
            ]
        ],
        'error_responses' => [],
        'notes' => 'Slots are {{placeholder}} names. slots and uses_components are always JSON lists, and uses_components reads a component stored as a list of nodes whole. Variables array includes type detection: textKey for translatable content, param for URL/attribute values (a param carries paramName and parentTag: the attribute and the tag holding it). A placeholder passed into a nested component call takes the type that component gives it; a component stored as a list of nodes is read whole. Variables a component\'s __enums__ resolves are left out, and each enum\'s source is listed once as type enum with its options and default. Every command that lists or fills a component\'s slots reads them the same way (getComponent, addComponentToNode, editComponentToNode, insertSnippet). System placeholders (__ prefix) are filtered out. removal_order lists every component\'s name, each one after every component that uses it, so remove page repeat placements first and then delete components in that order; where nothing forces an order the names keep the list\'s order, and components that use each other, with those only they use, come last. Use editStructure with type="component" to create or update a component, and deleteComponent to delete one.'
    ],
    
    'getComponent' => [
        'description' => 'Gets a single component by name with full structure, variables, and preview data. Expands nested component references for rendering.',
        'method' => $__help_methods['getComponent'],
        'parameters' => [
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Component name (filename without .json extension)'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getComponent?name=footer-link [HTTP 200 components.get_success]',
        'success_response' => [
            'status' => 200,
            'code' => 'components.get_success',
            'message' => 'Component loaded: footer-link',
            'data' => [
                'name' => 'footer-link',
                'structure' => [
                    'tag' => 'a',
                    'params' => [
                        'href' => '{{href}}',
                        'target' => '{{target}}'
                    ],
                    'children' => [
                        [
                            'textKey' => '{{label}}'
                        ]
                    ]
                ],
                'variables' => [
                    [
                        'name' => 'href',
                        'type' => 'param',
                        'paramName' => 'href',
                        'parentTag' => 'a'
                    ],
                    [
                        'name' => 'target',
                        'type' => 'param',
                        'paramName' => 'target',
                        'parentTag' => 'a'
                    ],
                    [
                        'name' => 'label',
                        'type' => 'textKey'
                    ]
                ],
                'uses_components' => [],
                'previewStructure' => '(present only when nested components are expanded)',
                'translations' => '(present only when the expanded structure names translated keys) {"en": {"key": "value"}}'
            ]
        ],
        'error_responses' => [
            '400.components.invalid_name' => 'Invalid component name.',
            '400.components.name_required' => 'Component name is required.',
            '404.components.not_found' => 'Component not found.',
            '422.components.invalid_json' => 'The component file on disk is not valid JSON; the decoder message is returned.',
            '500.components.read_error' => 'Failed to read component file.'
        ],
        'notes' => 'variables lists the component\'s slots as listComponents lists them. Returns previewStructure only when nested component references exist. Translations are loaded from project translation files for all textKeys in the expanded structure.'
    ],
    
    'findComponentUsages' => [
        'description' => 'Finds all pages, menu, footer, and other components that use a specific component. Essential for safe delete/rename operations.',
        'method' => $__help_methods['findComponentUsages'],
        'parameters' => [
            '{component}' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Component name to search for (URL segment). Required unless the component query parameter is supplied.',
                'example' => 'menu-card'
            ],
            'component' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Component name to search for, as a parameter instead of a URL segment. Required when the URL segment is absent. The URL segment wins when both are present.',
                'example' => 'menu-card'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/findComponentUsages/menu-card [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => "Component 'menu-card' is used in 5 location(s)",
            'data' => [
                'component' => 'menu-card',
                'is_used' => true,
                'can_delete' => true,
                'delete_warning' => 'Warning: component is used in pages/menu/footer',
                'total_usages' => 5,
                'used_in' => ['page:home', 'page:about', 'menu'],
                'usages' => [
                    'pages' => [
                        [
                            'name' => 'home',
                            'type' => 'page',
                            'locations' => ['0.2', '0.3'],
                            'count' => 2
                        ],
                        [
                            'name' => 'about',
                            'type' => 'page',
                            'locations' => ['0.1'],
                            'count' => 1
                        ]
                    ],
                    'menu' => [
                        'type' => 'menu',
                        'locations' => ['0.0', '0.1'],
                        'count' => 2
                    ],
                    'footer' => null,
                    'components' => []
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.missing_parameter' => 'Component name not provided',
            '400.validation.invalid_format' => 'Component name is not a bare component name (letter first, then letters, digits, hyphens and underscores, max 64 - never a path)',
            '404.file.not_found' => 'Component does not exist'
],
        'notes' => 'can_delete is false when another component or a page repeat uses this component. Other page, menu and footer references give a warning and allow deletion. Use before deleting a component (deleteComponent) to understand impact. Locations array contains node IDs where component is referenced. Each location is a node id in the dot notation getStructure and deleteNode take (0.2.1). A page is named by its route, as every page command takes it (home, blog/:slug). A page repeat contributes one use, even when its collection is empty. Such a page entry gives repeat_count and prevents deletion.'
    ],
    
    'renameComponent' => [
        'description' => 'Renames a component and updates all references in pages, menu, footer, and other components.',
        'method' => $__help_methods['renameComponent'],
        'parameters' => [
            'oldName' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Current component name. Can use "from" as an alias.',
                'example' => 'menu-card',
                'alias' => 'from',
                'validation' => 'A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'newName' => [
                'required' => true,
                'type' => 'string',
                'description' => 'New component name. Can use "to" as an alias.',
                'example' => 'nav-card',
                'alias' => 'to',
                'validation' => 'A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/renameComponent with body: {"oldName": "menu-card", "newName": "nav-card"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => "Component renamed from 'menu-card' to 'nav-card' (5 references updated)",
            'data' => [
                'oldName' => 'menu-card',
                'newName' => 'nav-card',
                'references_updated' => 5,
                'files_updated' => [
                    [
                        'file' => 'pages/home/home.json',
                        'references' => 3
                    ],
                    [
                        'file' => 'menu.json',
                        'references' => 2
                    ]
                ],
                'errors' => null
            ]
        ],
        'error_responses' => [
            '400.validation.missing_parameter' => 'oldName or newName not provided',
            '400.validation.invalid_format' => 'A component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '404.file.not_found' => 'Source component does not exist',
            '409.file.already_exists' => 'Target component name already exists',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_rename_failed' => 'Failed to rename component file.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Renames file and updates all references atomically. Use findComponentUsages first to preview impact. The proposed definitions and references are checked against repeat placements before any file is changed.'
    ],
    
    'deleteComponent' => [
        'description' => 'Deletes a component definition. Refuses deletion while another component or a page repeat uses it. Warns about other page, menu and footer references.',
        'method' => $__help_methods['deleteComponent'],
        'parameters' => [
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Name of the component to delete',
                'example' => 'menu-card',
                'validation' => 'A letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteComponent with body: {"name": "menu-card"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Component deleted successfully (with warnings)',
            'data' => [
                'type' => 'component',
                'name' => 'menu-card',
                'deleted' => true,
                'warnings' => ['Used in 1 page(s): home', 'Used in menu', 'Used in footer'],
                'usages' => ['pages' => [['name' => 'home', 'type' => 'page', 'locations' => ['0'], 'count' => 1]], 'menu' => ['type' => 'menu', 'locations' => ['0'], 'count' => 1], 'footer' => ['type' => 'footer', 'locations' => ['0'], 'count' => 1], 'components' => []]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing name parameter',
            '400.validation.invalid_type' => 'The name parameter must be a string',
            '400.validation.invalid_format' => 'The name does not follow the shared component naming rule',
            '400.operation.denied' => 'Another component uses this one. data.used_by_components lists the components to edit first.',
            '403.auth.forbidden' => 'The caller is not granted content.write in this project',
            '404.file.not_found' => 'The named component does not exist',
            '500.server.file_delete_failed' => 'Failed to delete component file'
        ],
        'notes' => 'The one command that deletes a component: an empty structure sent to editStructure leaves an empty component. Only the component definition is removed. Use findComponentUsages to see where it is used. Warnings are null when there are no references. A placement in a page repeat prevents deletion and names the page.'
    ],

    'duplicateComponent' => [
        'description' => 'Creates a copy of an existing component with a new name. References are NOT updated - creates independent copy.',
        'method' => $__help_methods['duplicateComponent'],
        'parameters' => [
            'source' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Source component name to copy. Can use "from" as an alias.',
                'example' => 'menu-card',
                'alias' => 'from',
                'validation' => 'A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Name for the new component. Can use "to" as an alias.',
                'example' => 'menu-card-v2',
                'alias' => 'to',
                'validation' => 'A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/duplicateComponent with body: {"source": "menu-card", "name": "menu-card-v2"} [HTTP 201 operation.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'operation.created',
            'message' => "Component 'menu-card-v2' created as copy of 'menu-card'",
            'data' => [
                'source' => 'menu-card',
                'name' => 'menu-card-v2',
                'file' => 'components/menu-card-v2.json',
                'size' => 512
            ]
        ],
        'error_responses' => [
            '400.validation.missing_parameter' => 'source or name not provided',
            '400.validation.invalid_format' => 'A component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '404.file.not_found' => 'Source component does not exist',
            '409.file.already_exists' => 'Target component name already exists',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.directory_create_failed' => 'Failed to create components directory.',
            '500.server.file_read_failed' => 'Failed to read source component.',
            '500.server.file_write_failed' => 'Failed to create new component file.',
            '500.validation.invalid_json' => 'Source component contains invalid JSON.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'The source component holds an attribute the write gate refuses (see editStructure). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Creates independent copy. Existing pages using original component are NOT modified. Use to create variations of components. Repeat placements affected by the copy are checked before the new definition is written.'
    ],
    
    'listPages' => [
        'description' => 'Lists all JSON page structures with metadata. Shows route status and components used.',
        'method' => $__help_methods['listPages'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/listPages [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Pages listed successfully',
            'data' => [
                'pages' => [
                    [
                        'name' => 'home',
                        'file' => 'templates/model/json/pages/home/home.json',
                        'valid' => true,
                        'has_route' => true,
                        'route_url' => '/home',
                        'components_used' => ['menu-link', 'footer-link'],
                        'node_count' => 15,
                        'size' => 1024,
                        'modified' => '2025-01-15 10:30:00'
                    ]
                ],
                'count' => 4,
                'with_routes' => 3,
                'orphaned' => 1,
                'directory' => '<secure>/projects/<projectId>/templates/model/json/pages/'
            ]
        ],
        'error_responses' => [],
        'notes' => 'Pages without routes (orphaned) are JSON files that exist but have no route defined, a special page such as 404 among them. Use addRoute and deleteRoute to create and delete a page, and editStructure with type="page" to update one.'
    ],
    
    // =========================================================================
    // NODE MANAGEMENT (Visual Editor)
    // =========================================================================
    
    'moveNode' => [
        'description' => 'Moves a node from one position to another within a structure. Handles same-level reordering and cross-level moves with automatic index adjustment. The node is put back by the insert every command shares.',
        'method' => $__help_methods['moveNode'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for type=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'sourceNodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID to move (dot-notation path)',
                'example' => '0.2.1'
            ],
            'targetNodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Target position node ID',
                'example' => '0.3'
            ],
            'position' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Where the node lands relative to targetNodeId: before or after it (its sibling), inside (its first child) or inside-end (its last child: what the visual editor\'s drag and drop sends for a drop inside an element). Default "after". Inside or inside-end, a target that cannot hold children (a text node, a component call, or a void element such as img, input or br) is refused.',
                'example' => 'before'
            ]
        ],
        'example_patch' => 'PATCH /management/p/<projectId>/moveNode with body: {"type": "page", "name": "home", "sourceNodeId": "0.2.1", "targetNodeId": "0.3", "position": "after"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Node moved successfully',
            'data' => [
                'type' => 'page',
                'name' => 'home',
                'sourceNodeId' => '0.2.1',
                'targetNodeId' => '0.3',
                'position' => 'after',
                'newNodeId' => '0.4',
                'file' => 'templates/model/json/pages/home/home.json'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing required parameter',
            '400.validation.invalid_value' => 'Invalid type, a position other than before, after, inside or inside-end, or a target that is the source itself or one of its descendants.',
            '400.operation.failed' => 'The move could not be applied: the source node could not be removed, the target could no longer be found once the source was removed, or the target cannot hold children, inside or inside-end (a text node, a component call, or a void element such as img, input or br: "The target node is an img element, which cannot hold children"). The structure file is left unchanged.',
            '400.validation.invalid_format' => 'Invalid sourceNodeId format. Use dot notation like \'0.2.1\'. Invalid targetNodeId format. Use dot notation like \'0.2.1\'. Structure too deeply nested (max 50 levels). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '404.file.not_found' => 'Structure file not found.',
            '404.node.not_found' => 'The sourceNodeId or the targetNodeId does not resolve to a node in the structure.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both, or its route has no structure file.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to write structure file.',
            '500.server.internal_error' => 'Invalid JSON in structure file. Failed to encode structure to JSON.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form).',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Atomic move operation with proper index adjustment. Use in Visual Editor drag & drop. Components are moved as single units. "inside" puts the node first among the target\'s children, as every insert command does; "inside-end" puts it last, as addNode does with it. **Component node paths**: For type=component, children are "0", "1", etc. (the root has no node ID and cannot be moved).'
    ],
    
    'deleteNode' => [
        'description' => 'Deletes a node and all its children from a structure, with automatic cleanup of the translation keys nothing else on the site uses.',
        'method' => $__help_methods['deleteNode'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for type=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID to delete (dot-notation path). A deletion is refused only for what it brings itself: a fault another node of the structure already had does not stop it.',
                'example' => '0.2.1'
            ],
            'keepTranslationKeys' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Keep every translation key the deleted node referenced. By default each one nothing else on the site uses is removed from every language along with the node; a key the site still uses elsewhere is always kept.',
                'example' => 'true',
                'default' => false
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteNode with body: {"type": "page", "name": "home", "nodeId": "0.2.1"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Node deleted successfully',
            'data' => [
                'type' => 'page',
                'name' => 'home',
                'nodeId' => '0.2.1',
                'deletedNode' => [
                    'tag' => 'p',
                    'component' => null,
                    'hasChildren' => true
                ],
                'file' => 'templates/model/json/pages/home/home.json',
                'translationKeysRemoved' => 2,
                'translationKeys' => ['home.item1', 'home.item2', 'alt.team_photo_jpg'],
                'translationKeysKept' => ['alt.team_photo_jpg']
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing required parameter',
            '400.validation.invalid_value' => 'Invalid type value',
            '400.operation.failed' => 'Failed to delete node.',
            '400.validation.invalid_format' => 'Invalid nodeId format. Use dot notation like \'0.2.1\'. A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '404.file.not_found' => 'Structure file not found.',
            '404.node.not_found' => 'The nodeId does not resolve to a node in the structure.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both, or its route has no structure file.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to write structure file.',
            '500.server.internal_error' => 'Invalid JSON in structure file. Failed to encode structure to JSON.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form); or keepTranslationKeys says neither yes nor no.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Recursively deletes all children. translationKeys lists the keys the deleted node and its children name, by the rule getTranslationKeys reads every structure with (a text, a translated attribute — alt, placeholder, title, aria-label, aria-placeholder, aria-description — holding a key, a call argument that is looked up, a placed component\'s data where it lands in one; in a component\'s own file a value still holding a slot names none). Once the structure is written, each of them the site still uses elsewhere (another element, another page, a component, the key a picture\'s description holds in Media, …: getTranslationKeys\' notes say what counts) is kept and named in translationKeysKept; the others are removed from every language file, and translationKeysRemoved counts those removed. keepTranslationKeys keeps every key (translationKeysRemoved 0). Use in Visual Editor with Del key. **Component node paths**: For type=component, children are "0", "1", etc. (the root has no node ID and cannot be deleted). A component whose root is a plain <div>, with nothing else on it, is empty ([]) once its last element is deleted; reloadPreview then says that the editor must read it again.'
    ],
    
    'addNode' => [
        'description' => 'Adds a node to a structure. Two modes: TAG (default, nodeKind=tag) inserts an HTML tag element with its params; TEXT (nodeKind=text) inserts a bare text node — either a RAW literal or a translation key picked/created by the client. Validates mandatory params per tag.',
        'method' => $__help_methods['addNode'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for type=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'targetNodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Reference node ID for positioning (or "root" for the structure root)',
                'example' => '0.2'
            ],
            'position' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Where to insert: before or after the target (its sibling), inside (its first child) or inside-end (its last child: what the visual editor\'s Text tab sends for Inside). Default "after"; forced inside when targetNodeId="root". Inside or inside-end, a target that cannot hold children (a component call, a text node, or a void element such as img, input or br) is refused with 400 operation.failed.',
                'example' => 'after',
                'default' => 'after'
            ],
            'nodeKind' => [
                'required' => false,
                'type' => 'string',
                'description' => 'What to add: "tag" (default — HTML tag element) or "text" (bare text node).',
                'example' => 'text',
                'allowed_values' => ['tag', 'text'],
                'default' => 'tag'
            ],
            'tag' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'HTML tag name. REQUIRED when nodeKind=tag (default); omit for nodeKind=text.',
                'example' => 'div'
            ],
            'params' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Tag attributes including mandatory ones (href for <a>, src/alt for <img>, etc.). A <video> or an <audio> needs no src: it names its file by src, or by <source> nodes added inside it next (one per file). Ignored for nodeKind=text. The attributes the translation system fills (placeholder, title, aria-label, aria-placeholder, aria-description) are dropped, except one the tag takes as a translation key: an iframe\'s title is kept, the key its page translates.',
                'example' => '{"class": "card", "href": "/contact"}'
            ],
            'textKey' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'For nodeKind=tag: an OPTIONAL explicit translation key to attach as a text child of the new tag; a tag element otherwise comes in empty. For nodeKind=text + textRaw=false: REQUIRED — the translation key picked/created by the client (the client text-key picker calls setTranslationKeys to write the value, then passes the key here).',
                'example' => 'home.greeting'
            ],
            'textValue' => [
                'required' => false,
                'type' => 'string',
                'description' => 'For nodeKind=text + textRaw=true (a textRaw that says neither yes nor no is refused): the literal text, empty when omitted. Stored as the new node\'s textKey = "__RAW__"+textValue (rendered verbatim, no translation lookup).',
                'example' => 'Hello world'
            ],
            'textRaw' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'For nodeKind=text: when true, textValue becomes a __RAW__ literal; when false, the client-provided textKey is inserted as-is.',
                'example' => true,
                'default' => false
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/addNode with body: {"type":"page","name":"home","targetNodeId":"0.2","position":"after","tag":"a","params":{"href":"/contact","class":"btn"}} (a tag) [HTTP 200 operation.success] or {"type":"page","name":"home","targetNodeId":"0.2","position":"inside-end","nodeKind":"text","textRaw":true,"textValue":" — "} (raw text) [HTTP 200 operation.success] or {"type":"page","name":"home","targetNodeId":"0.2","position":"inside","nodeKind":"text","textKey":"home.greeting"} (a translation key) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Node added successfully',
            'data' => [
                'type' => 'page',
                'name' => 'home',
                'newNodeId' => '0.3',
                'newNode' => [
                    'tag' => 'a',
                    'params' => [
                        'href' => '/contact'
                    ],
                    'children' => []
                ],
                'position' => 'after',
                'targetNodeId' => '0.2',
                'file' => 'templates/model/json/pages/home/home.json',
                'html' => '<a href="/contact" data-qs-node="0.3" ...>...</a>'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing required parameter (e.g., tag for nodeKind=tag; textKey for nodeKind=text + textRaw=false), a mandatory param of the tag (e.g., href for <a>), none of a group the tag needs one of (a <source> needs src or srcset: errors[0].missing names the group and oneOf is true), or the name an input of this type needs to be submitted with a form',
            '400.validation.invalid_value' => 'Invalid tag, position, or nodeKind',
            '400.validation.unsafe_param' => 'A param the renderer would refuse: an attribute NAME outside [letters, digits, underscore, colon, hyphen]; a raw on* handler (use {{call:...}} syntax); a disallowed URL scheme (only http, https, mailto, tel); or a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name starting data-consent-, or a name outside those characters). errors[0] is field "params" and reason "unsafe_value". Or, once the new node is in place, a node of the structure about to be written holds such an attribute (an iframe\'s data-bind-attr naming its src or sandbox, a meta\'s naming its content or http-equiv, and a meta refreshing the page to an address with a disallowed URL scheme among them), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type): errors[0] is then field "structure", with the node, the attribute and the reason, as every structure writer answers. Nothing is written.',
            '400.operation.failed' => 'Failed to insert node: inside or inside-end (or at "root") a target that cannot hold children — a component call, a text node, or a void element such as img, input or br: "The target node is an img element, which cannot hold children" (at "root": "The structure root is …").',
            '400.validation.blocked_tag' => 'Tag is blocked for security reasons.',
            '400.validation.invalid_format' => 'Invalid targetNodeId format. Use dot notation like \'0.2.1\' or \'root\'. Structure too deeply nested (max 50 levels). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '400.validation.reserved_attribute' => 'Cannot use reserved attribute. Attributes starting with \'data-qs-\' are reserved for QuickSite. Use a different prefix like \'data-custom-\' or \'data-app-\'.',
            '404.file.not_found' => 'Structure file not found.',
            '404.node.not_found' => 'The targetNodeId does not resolve to a node in the structure.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both, or its route has no structure file.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to write structure file.',
            '500.server.internal_error' => 'The structure file on disk is not valid JSON; the decoder message is returned.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). tag, textKey or textValue that is neither a string nor a number; params that is no object, or an attribute in it whose value is a list or an object. errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'TAG mode adds a tag element that comes in EMPTY by default. Pass an explicit `textKey` to attach a translation-key text child at add-time, or leave empty and use the dedicated TEXT mode + the Text-mode inline editor (Text tool) afterwards. TEXT mode adds a bare `{textKey:...}` text node — set `textRaw=true` + `textValue` for a literal, or pass an explicit `textKey` (the visual editor\'s text-key picker handles key creation + translation write via setTranslationKeys before calling addNode). Position "inside" moves existing text children of the target into the new tag node; this move logic is skipped for TEXT inserts, and at the root of a component that is a plain <div> with nothing else on it, whose elements stand side by side as a page\'s do. For components, use addComponentToNode. **Component node paths**: For type=component, the root has no node ID and children are "0", "1", etc. (differs from pages where root elements start at "0"). targetNodeId "root" inserts at the structure\'s root, by the one rule every command that inserts there shares: a structure whose root is a list of nodes (every page, menu and footer) takes the new node as its first entry; one whose root is a single node (a component) takes it as its first child, and an empty component takes it inside a plain <div>; either way its id is "0". A root that cannot hold children (a component call, a text node, a void element such as img) is refused.'
    ],

    'addComplexElement' => [
        'description' => 'Insert a wizard-built subtree (form scaffold, select, list, field row, etc.) atomically — single command dispatches to the right builder by kind, splices the produced subtree in one write.',
        'method' => $__help_methods['addComplexElement'],
        'parameters' => [
            'kind' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Builder kind to dispatch to. Built-ins: field-row, form-scaffold, select, list. Lowercase + hyphens only.',
                'example' => 'list'
            ],
            'config' => [
                'required' => true,
                'type' => 'object',
                'description' => 'Builder-specific config. Shape depends on kind (see Complex Element wizard docs). form-scaffold refuses a password field in a form whose method is GET or sent by a URL-mode submitMethod GET, and a submitMethod outside POST, GET, PUT, PATCH, DELETE.',
                'example' => '{"tag": "ul", "items": [{"labelKey": "menu.home"}, {"labelKey": "menu.about"}]}'
            ],
            'structType' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'pageName' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for structType=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'targetNodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Reference node ID for positioning (dot-notation like "0.2.1") or the literal "root" to splice at the top of the structure.',
                'example' => '0.2'
            ],
            'position' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Where to insert relative to targetNodeId: before, after, or inside. Default "after". Forced to "inside" when targetNodeId="root". Inside a target that cannot hold children (a component call, a text node, or a void element such as img, input or br) is refused with 400 operation.failed.',
                'default' => 'after',
                'example' => 'inside'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/addComplexElement with body: {"kind": "list", "config": {"tag": "ul", "items": [{"labelKey": "menu.home"}, {"labelKey": "menu.about"}]}, "structType": "page", "pageName": "home", "targetNodeId": "0", "position": "inside"} [HTTP 201 operation.success]',
        'success_response' => [
            'status' => 201,
            'code' => 'operation.success',
            'message' => 'Complex element \'<kind>\' inserted',
            'data' => [
                'kind' => 'list',
                'newNodeId' => '0.0',
                'newNode' => '{"tag": "ul", "children": [...]}',
                'targetNodeId' => '0',
                'position' => 'inside',
                'structType' => 'page',
                'pageName' => 'home',
                'startingTexts' => '{"en": ["form.signin.github"], "fr": ["form.signin.github"], "default": ["form.signin.github"]} (the keys given a starting text, per translation file; [] when none)',
                'startingTextsFailed' => '["fr"] (present only when a translation file could not be written; the element was inserted)'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing required parameter (kind, config, structType, targetNodeId)',
            '400.validation.invalid_format' => 'Invalid kind format or invalid targetNodeId format, or the builder emitted a component reference that is not a bare component name (see editStructure). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
'400.validation.invalid_value' => 'Invalid structType or position',
            '400.complex_element.build_failed' => 'Builder rejected the config (e.g. list with no items, select with duplicate option values, a form-scaffold whose password field would be sent by GET), or a password field would land in a form whose own method is GET; the message says which',
            '404.complex_element.unknown_kind' => 'No builder registered for the requested kind (response includes availableKinds list)',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both, or its route has no structure file.',
            '404.node.not_found' => 'Target node not found at the given dot path',
            '413.validation.size_limit_exceeded' => 'A file this command writes - the structure, or a translation file a starting text goes into - would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.complex_element.build_failed' => 'Builder threw unexpectedly or returned a malformed node',
            '400.operation.failed' => 'Failed to insert subtree: inside (or at "root") a target that cannot hold children — a component call, a text node, or a void element such as img, input or br: "The target node is an img element, which cannot hold children" (at "root": "The structure root is …").',
            '400.validation.blocked_tag' => 'Builder emitted tag, which is not allowed (security restriction).',
            '404.file.not_found' => 'Structure file not found.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to write structure file.',
            '500.server.internal_error' => 'Builder failed unexpectedly. See server log. Invalid JSON.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). kind that is no string; config that is no object; or a list or an object in config where one text or number belongs (config.items[0].labelKey). errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'After save, the emitted subtree is INDISTINGUISHABLE from a hand-built one — same JSON shape, same renderer, editable with the regular visual-editor tools. Wizard is build-time only; nothing at render time knows the element came from here. Builders live in <secure>/src/classes/complexElements/*.php as ComplexElementBuilder subclasses and are auto-discovered by the dispatcher. Drop a new builder file + a matching <public>/admin/.../contextual-complex/complex-<kind>.js wizard to add a kind — zero registration. Before, after and inside a node follow the rule addNode follows, the one every positional insert shares. targetNodeId "root" inserts at the structure\'s root, by the one rule every command that inserts there shares: a structure whose root is a list of nodes (every page, menu and footer) takes the new node as its first entry; one whose root is a single node (a component) takes it as its first child, and an empty component takes it inside a plain <div>; either way its id is "0". A root that cannot hold children (a component call, a text node, a void element such as img) is refused with 400 operation.failed. STARTING TEXTS: a translation key the element names that has no text gets a starting text, written into every translation file the project\'s pages read - on a multilingual project each listed language\'s file that exists and default.json, on a monolingual one default.json - only where the key is absent or empty there: a text is never replaced, no language file is created, and the texts are checked with the structure, so a refused command writes neither. oauth-button: its label key gets the word complexElements.oauthButton.label of <secure>/src/translations/<lang>.json ("Sign in with {{provider}}" in en.json) around the provider\'s name from the provider list, in the file\'s language (default.json in the default language); a language with no word file takes its base language\'s, else English. form-scaffold: each field\'s label key gets the field\'s name, _ and - read as spaces, its first letter capitalised, the same in every language. A password field is never sent by GET: a form-scaffold whose method is GET, or whose URL-mode submitMethod is GET, refuses one, and so does a subtree holding one placed in a form whose own method attribute is GET (the nearest form above it decides; a form with no method is left). The rule is this command\'s: a form written by addNode, editNode, editStructure, insertSnippet, moveNode or an import is not checked. breadcrumb: its label key breadcrumb.label, the navigation\'s name a screen reader reads (aria-label), gets the word visitor.aria.breadcrumb of <secure>/src/translations/<lang>.json ("Breadcrumb" in en.json), in the file\'s language. The other kinds name only keys the author picked, and write none.'
    ],

    'duplicateNode' => [
        'description' => 'Duplicates a node with all its children, generating new unique translation keys to prevent collisions.',
        'method' => $__help_methods['duplicateNode'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for type=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID to duplicate (dot-notation path)',
                'example' => '0.2.1'
            ],
            'copyTranslations' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Copy translation values from source keys to new keys',
                'default' => true,
                'example' => 'true'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/duplicateNode with body: {"type": "page", "name": "home", "nodeId": "0.2.1"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Node duplicated successfully',
            'data' => [
                'type' => 'page',
                'name' => 'home',
                'sourceNodeId' => '0.2.1',
                'newNodeId' => '0.2.2',
                'translationKeysMapped' => 2,
                'keyMappings' => [
                    'home.item1' => 'home.item4',
                    'home.item2' => 'home.item5'
                ],
                'translationsCopied' => true,
                'html' => '<div>...rendered HTML...</div>'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing required parameter',
            '400.validation.invalid_value' => 'Invalid type value, or the root of a structure that is not a component',
            '400.operation.failed' => 'Component root has no children to duplicate. Failed to insert duplicated node.',
            '400.validation.invalid_format' => 'Invalid nodeId format. Use dot notation like \'0.2.1\'. Structure too deeply nested (max 50 levels). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it). Or a word it writes clashes with the shape of a words file (a word where a group of words must go, or a group where a word goes), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, errors[] and data.collisions name each clash, and nothing was written, the structure included.',
            '404.file.not_found' => 'Structure file not found.',
            '404.node.not_found' => 'The nodeId does not resolve to a node in the structure.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both, or its route has no structure file.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to write structure file; the copies\' words written are put back.',
            '500.server.internal_error' => 'Invalid JSON in structure file. Failed to encode structure to JSON.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form); or copyTranslations says neither yes nor no.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Creates a deep copy of the node and all children. Generates new unique translation keys for textKey and translatable attributes (alt, placeholder, title, aria-label, aria-placeholder, aria-description). New keys follow pattern {prefix}.item{N+1}, N the highest number a key holds, as a word or as a group. With copyTranslations (the default) each copy\'s key takes the original\'s word in every project language that holds one, read where that language\'s pages read it, and an empty word in the default language where it holds none; without it, an empty word in the default language. The words are written through the shared translation writer, which copies the default language\'s into default.json, once the copy passes every check and before the structure is written. Returns rendered HTML for live DOM update. **Component node paths**: For type=component, children are "0", "1", etc. (the root has no node ID and cannot be duplicated). A raw value (__RAW__) is copied as written: no key is made for it and nothing is translated.'
    ],
    
    'editNode' => [
        'description' => 'Edits an existing tag node: change tag type, add/update/remove params, change textKey reference.',
        'method' => $__help_methods['editNode'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for type=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID to edit',
                'example' => '0.2.1'
            ],
            'tag' => [
                'required' => false,
                'type' => 'string',
                'description' => 'New tag type (validates mandatory params)',
                'example' => 'a'
            ],
            'addParams' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Params to add or update. The attributes the translation system fills (placeholder, title, aria-label, aria-placeholder, aria-description) are dropped, except one the node\'s tag (the new tag, when tag changes) takes as a translation key: an iframe\'s title is kept, the key its page translates.',
                'example' => '{"href": "/new-link", "class": "btn"}'
            ],
            'removeParams' => [
                'required' => false,
                'type' => 'array',
                'description' => 'Param names to remove (cannot remove mandatory params, nor src from a <video> or an <audio> holding no <source>)',
                'example' => '["data-old", "aria-hidden"]'
            ],
            'textKey' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Change textKey reference (edge case)',
                'example' => 'home.newKey'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/editNode with body: {"type": "page", "name": "home", "nodeId": "0.2", "addParams": {"class": "highlight"}, "removeParams": ["data-temp"]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Node edited successfully',
            'data' => [
                'type' => 'page',
                'name' => 'home',
                'nodeId' => '0.2',
                'file' => 'templates/model/json/pages/home/home.json',
                'html' => '<div class="highlight">...</div>',
                'changes' => [
                    'addedParams' => ['class'],
                    'removedParams' => ['data-temp']
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing required parameter, or the tag a tag change lands on lacks a mandatory param (e.g., href for <a>) or every param of a group it needs one of (a <source> needs src or srcset: errors[0].missing names the group and oneOf is true)',
            '400.validation.invalid_value' => 'Invalid tag type; the node is a component node (use editComponentToNode), a text node (use setTranslationKeys) or otherwise not a tag node; or removeParams names a mandatory param of the tag, or the last one left of a group it needs one of (src or srcset on a <source>), or src of a <video> or an <audio> that holds no <source>: it would name no file (cannotRemove ["src"], reason names_no_file)',
            '400.validation.empty_value' => 'addParams contains keys with empty/null values — use removeParams to drop a key',
            '400.validation.reserved_attribute' => 'addParams contains a reserved data-qs-* attribute (auto-managed by QuickSite)',
            '400.validation.unsafe_param' => 'A param the renderer would refuse: an attribute NAME outside [letters, digits, underscore, colon, hyphen]; a raw on* handler (use {{call:...}} syntax); a disallowed URL scheme (only http, https, mailto, tel); or a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name starting data-consent-, or a name outside those characters). errors[0] is field "addParams" and reason "unsafe_value". Or, once the edit is applied, a node of the structure about to be written holds such an attribute (an iframe\'s data-bind-attr naming its src or sandbox, a meta\'s naming its content or http-equiv, and a meta refreshing the page to an address with a disallowed URL scheme among them), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type): errors[0] is then field "structure", with the node, the attribute and the reason, as every structure writer answers. Nothing is written.',
            '400.operation.failed' => 'Failed to edit node.',
            '400.validation.blocked_tag' => 'Tag is blocked for security reasons.',
            '400.validation.invalid_format' => 'Invalid nodeId format. Use dot notation like \'0.2.1\'. Structure too deeply nested (max 50 levels). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it). Or a word it writes clashes with the shape of a words file (a word where a group of words must go, or a group where a word goes), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, errors[] and data.collisions name each clash, and nothing was written, the structure included.',
            '404.file.not_found' => 'Structure file not found.',
            '404.node.not_found' => 'The nodeId does not resolve to a node in the structure.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both, or its route has no structure file.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to write structure file; the word written for a generated key is put back.',
            '500.server.internal_error' => 'The structure file on disk is not valid JSON; the decoder message is returned.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). tag or textKey that is neither a string nor a number; addParams that is no object, or an attribute in it whose value is a list or an object; removeParams that is no list, or an entry of it that is no attribute name. errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Does NOT edit translation values (use setTranslationKeys). Cannot edit component nodes or pure text nodes. After tag change, validates mandatory params are present. **A video or an audio** names its file by src or by its <source> children: one holding neither (being built: addNode makes it so) takes any edit but the removal of a src it holds; a tag change takes src off with the old tag, as a mandatory param. Returns rendered HTML for live DOM updates. data.changes holds what moved: tag (from, to), addedParams, removedParams, textKey. **Component node paths**: For type=component, the root has no node ID and children are "0", "1", etc. **A generated key**: a tag change that gives an empty element its first text names a new key ({prefix}.item{N}, a number no key holds, as a word or as a group) and writes it an empty word in the project\'s default language, through the shared translation writer, which copies it into default.json; a key that already holds a text keeps it. **addParams**: empty/null values are rejected — use removeParams to drop a key.'
    ],
    
    'addComponentToNode' => [
        'description' => 'Adds a component instance to a structure with auto-generated textKeys for text-type variables.',
        'method' => $__help_methods['addComponentToNode'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for type=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'targetNodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Reference node ID for positioning, or the literal "root" for the structure\'s root',
                'example' => '0.2'
            ],
            'position' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Where to insert: before, after (the default), or inside (the component becomes the target\'s first child); forced to inside when targetNodeId is "root". Inside a target that cannot hold children (a component call, a text node, or a void element such as img, input or br) is refused with 400 operation.failed.',
                'example' => 'after'
            ],
            'component' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Component name from listComponents',
                'example' => 'menu-card'
            ],
            'data' => [
                'required' => false,
                'type' => 'object',
                'description' => 'What the component\'s variables hold, by name, with the leading $ or without it, and what its choices are read from (listComponents names them all). A text variable left out gets a key of its own. A name the component does not take is refused (400 validation.failed).',
                'example' => '{"href": "/contact"}'
            ],
            'params' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Per-instance attributes stamped on the inserted call site - a class, an id, aria-* and the like, or the binding attributes componentList mode reads. Keys must be non-empty strings; values may be string, boolean or numeric.',
                'example' => '{"class": "featured", "aria-label": "Primary navigation"}'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/addComponentToNode with body: {"type": "page", "name": "home", "targetNodeId": "0.2", "position": "after", "component": "menu-card", "data": {"href": "/about"}} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Component \'menu-card\' added successfully',
            'data' => [
                'nodeId' => '0.3',
                'component' => 'menu-card',
                'position' => 'after',
                'targetNodeId' => '0.2',
                'data' => [
                    'href' => '/about',
                    'label' => 'home.menu-card1.label'
                ],
                'variables' => [
                    [
                        'name' => 'href',
                        'type' => 'param',
                        'paramName' => 'href'
                    ],
                    [
                        'name' => 'label',
                        'type' => 'textKey',
                        'paramName' => null
                    ]
                ],
                'generatedTextKeys' => [
                    'label' => 'home.menu-card1.label'
                ],
                'translationsCreated' => ['home.menu-card1.label'],
                'instanceNumber' => 1,
                'html' => '<a class="menu-card" href="/about">...</a>'
            ]
        ],
        'error_responses' => [
            '500.server.file_write_failed' => 'The translation file could not be written.',
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.required' => 'Missing required parameter',
            '400.validation.failed' => 'data names something the component does not take: errors[] names each, reason unknown_variable. Nothing was added.',
            '400.validation.invalid_value' => 'Invalid type or position.',
            '400.operation.failed' => 'Inside (or at "root") a target that cannot hold children — a component call, a text node, or a void element such as img, input or br: "The target node is an img element, which cannot hold children" (at "root": "The structure root is …").',
            '400.validation.invalid_format' => 'Invalid targetNodeId format. Use dot notation like \'0.2.1\' or \'root\'. Invalid component name format. Structure too deeply nested (max 50 levels). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it). Or a word it writes clashes with the shape of a words file (a word where a group of words must go, or a group where a word goes), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, errors[] and data.collisions name each clash, and nothing was written, the structure included.',
            '404.error.notFound' => 'One of the four things the call needs does not exist: the component, the page, the structure file for the given type (and name), or the target node.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.error.fileRead' => 'Failed to read component file.',
            '500.error.fileWrite' => 'Failed to save structure file; the words written for its keys are put back.',
            '500.error.invalidJson' => 'Component has invalid JSON. Structure file has invalid JSON.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form).',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Auto-generates omitted textKeys as {struct}.{component}{N}.{var}. In a page repeat, supply the row binding in data as it will be written where it lands. A row-bound text uses __RAW__ and creates no translation key. The engine checks the bound placement before it writes. A successful insert touching a repeat answers reloadPreview. Creates empty translations, only once the insert passes every check, so a refused insert writes nothing: an empty word for each generated key in the project\'s default language, through the shared translation writer, which copies it into default.json (a key that already holds a text keeps it; translationsCreated lists the keys given one). Returns rendered HTML for live DOM insertion. System placeholders (__ prefix) are filtered out. targetNodeId "root" inserts at the structure\'s root, by the one rule every command that inserts there shares: a structure whose root is a list of nodes (every page, menu and footer) takes the new node as its first entry; one whose root is a single node (a component) takes it as its first child, and an empty component takes it inside a plain <div>; either way its id is "0". A root that cannot hold children (a component call, a text node, a void element such as img) is refused with 400 operation.failed. Before, after and inside a node follow the one rule every positional insert shares: the new node becomes the target\'s sibling just before or just after it, or its first child.'
    ],
    
    'editComponentToNode' => [
        'description' => 'Edits parameters and row bindings in an existing component placement.',
        'method' => $__help_methods['editComponentToNode'],
        'parameters' => [
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: menu, footer, page, or component',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Structure name (required for type=page/component)',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Component node ID to edit',
                'example' => '0.2'
            ],
            'data' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Updated parameters, or row bindings to text, addresses and enum choices in a page repeat. Omit data to leave all bindings unchanged. A variable is named with its leading $ or without it; what a choice is read from is a parameter too.',
                'example' => '{"href": "/new-target", "style": "primary"}'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/editComponentToNode with body: {"type": "page", "name": "home", "nodeId": "0.2", "data": {"href": "/contact"}} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Component \'menu-card\' updated successfully',
            'data' => [
                'nodeId' => '0.2',
                'component' => 'menu-card',
                'data' => [
                    'href' => '/contact',
                    'label' => 'menu.about'
                ],
                'changes' => [
                    [
                        'name' => 'href',
                        'type' => 'param',
                        'oldValue' => '/about',
                        'newValue' => '/contact'
                    ]
                ],
                'variables' => [
                    [
                        'name' => 'href',
                        'type' => 'param',
                        'paramName' => 'href'
                    ],
                    [
                        'name' => 'label',
                        'type' => 'textKey',
                        'paramName' => null
                    ]
                ],
                'html' => '<a class="menu-card" href="/contact">...</a>'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing required parameter',
            '400.validation.failed' => 'A variable could not be updated. errors[] names each: reason unknown_variable (the component takes no such name, the rule addComponentToNode follows) or textKey_not_editable (the value is an ordinary translation key).',
            '400.validation.invalid_format' => 'Invalid nodeId format. Use dot notation like \'0.2.1\'. Structure too deeply nested (max 50 levels). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '400.validation.invalid_value' => 'The type parameter is not one of menu, footer, page, component; or the node at nodeId is a tag node rather than a component node (use editNode for those).',
            '404.error.notFound' => 'One of the four things the call needs does not exist: the page, the structure file for the given type (and name), the node, or the component definition it points at.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.error.fileWrite' => 'Failed to save structure file.',
            '500.error.internal' => 'Failed to update node.',
            '500.error.invalidJson' => 'Structure file has invalid JSON. Component has invalid JSON.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form).',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'A row-bound text uses __RAW__ and creates no translation key. An enum choice is one row placeholder, with case-sensitive option names. Use setTranslationKeys to edit ordinary translations. A successful change touching a repeat answers reloadPreview. Values that do not change answer 200 with empty changes and no html.'
    ],
    
    'createAlias' => [
        'description' => 'Creates a URL redirect alias that points to an existing route. Supports 301 redirects or internal (transparent) routing.',
        'method' => $__help_methods['createAlias'],
        'parameters' => [
            'alias' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The alias URL path (with or without leading /)',
                'example' => '/old-page or legacy/path'
            ],
            'target' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The target page, or another alias for a redirect. "/" is stored as "/home", the first page',
                'example' => '/home or /docs/getting-started'
            ],
            'type' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Alias type: "redirect" (301 HTTP redirect) or "internal" (transparent). Default: redirect',
                'example' => 'redirect',
                'validation' => 'Must be "redirect" or "internal"'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/createAlias with body: {"alias": "/old-home", "target": "/home", "type": "redirect"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => "Alias '/old-home' created successfully",
            'data' => [
                'alias' => '/old-home',
                'target' => '/home',
                'type' => 'redirect',
                'redirect_code' => 301
            ]
        ],
        'error_responses' => [
            '400.api.error.invalid_parameter' => 'One of: type is neither "redirect" nor "internal"; the alias is not alphanumerics, dashes, underscores and slashes; the address contains a doubled slash; an internal alias targets another alias; the alias points at itself, as "/home" to "/" does; or the target is no existing route, page or alias, as "/" is in a project that has no home route.',
            '400.api.error.invalid_request' => 'The request has no body.',
            '400.api.error.missing_parameter' => 'Missing or invalid "alias" parameter. Missing or invalid "target" parameter.',
            '409.api.error.conflict' => 'The alias is the address of a page (a special page\'s included), which it would hide; or it is "/", which shows the first page and where no alias is looked for; or it starts with a language the router takes off; or it uses a reserved path; or it already exists: use deleteAlias first to modify it.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.api.error.write_failed' => 'Failed to save aliases.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'An alias is looked for before the pages are, so it cannot have a page\'s address, and addRoute makes no page at an alias\'s. An alias under a page (/guides/old) is taken. Nor can it be "/" or use a reserved path (management, assets, build, init, api). Delete an alias first to modify its target. Stored per project in <secure>/projects/<projectId>/data/aliases.json.'
    ],
    
    'deleteAlias' => [
        'description' => 'Deletes an existing URL redirect alias.',
        'method' => $__help_methods['deleteAlias'],
        'parameters' => [
            'alias' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The alias URL path to delete',
                'example' => '/old-page'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteAlias with body: {"alias": "/old-home"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => "Alias '/old-home' deleted successfully",
            'data' => [
                'deleted' => [
                    'alias' => '/old-home',
                    'target' => '/home',
                    'type' => 'redirect'
                ],
                'remaining_count' => 5
            ]
        ],
        'error_responses' => [
            '400.api.error.invalid_request' => 'The request has no body.',
            '400.api.error.missing_parameter' => 'Missing or invalid "alias" parameter.',
            '404.api.error.not_found' => 'Alias not found (no aliases exist). Alias not found.',
            '500.api.error.write_failed' => 'Failed to save aliases.'
        ],
        'notes' => 'Returns list of available aliases if the requested alias is not found.'
    ],
    
    'listAliases' => [
        'description' => 'Lists all URL redirect aliases with their targets and types.',
        'method' => $__help_methods['listAliases'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/listAliases [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Aliases listed successfully',
            'data' => [
                'aliases' => [
                    [
                        'alias' => '/old-home',
                        'target' => '/home',
                        'type' => 'redirect',
                        'redirect_code' => 301,
                        'created' => '2025-01-15 10:30:00'
                    ]
                ],
                'count' => 2,
                'by_type' => [
                    'redirect' => 2,
                    'internal' => 0
                ]
            ]
        ],
        'error_responses' => [
            '500.api.error.read_failed' => 'Failed to parse aliases file.'
        ],
        'notes' => 'Returns empty array if no aliases defined. Use createAlias to add new aliases.'
    ],
    
    // ==========================================
    // PROJECT MANAGEMENT COMMANDS
    // ==========================================
    
    'listProjects' => [
        'description' => 'Lists the CALLER\'s projects with metadata (id, name, routes, languages, size). The projects are those the user interface answers for the caller, whatever their role in each - there is no all-projects view.',
        'method' => $__help_methods['listProjects'],
        'parameters' => [],
        'example_get' => 'GET /management/listProjects [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Projects listed successfully',
            'data' => [
                'projects' => [
                    [
                        'project' => 'k7m2p9xq4',
                        'name' => 'My Website',
                        'path' => '<secure>/projects/k7m2p9xq4',
                        'exists' => true,
                        'has_config' => true,
                        'has_routes' => true,
                        'has_templates' => true,
                        'has_translations' => true,
                        'has_public_backup' => true,
                        'default_language' => 'en',
                        'languages' => ['en', 'fr'],
                        'multilingual' => true,
                        'routes_count' => 5,
                        'pages_count' => 5,
                        'translation_files' => ['default', 'en', 'fr'],
                        'size_bytes' => 2621440,
                        'size_human' => '2.5 MB',
                        'modified' => '2025-12-03 10:30:15'
                    ]
                ],
                'count' => 1,
                'projects_path' => '<secure>/projects/'
            ]
        ],
        'error_responses' => [],
        'notes' => 'project is the project\'s id - its folder, its /p/<projectId>/ address and the marker every project-scoped command takes, and a part of its pages\' host where the installation gives each project one, which only an id of lowercase letters, digits and inner hyphens, a letter first, can be; name is the name its owner gave it (renameProject), or the id when the project has none. Two projects may share a name: the id tells them apart. Projects you are not a member of are simply absent from the list. Your role in each is listMyMemberships\' to say. A user with no memberships gets an empty list. No project is privileged, so the list is sorted by name (case ignored), then by id. pages_count counts every page, nested ones included. size_bytes and size_human are the size the dashboard shows, from the project\'s last measurement; for a project that has none less than five minutes old, its files are counted for this answer.'
    ],
    

    'createProject' => [
        'description' => 'Creates a new empty project with basic structure and templates. Its id is drawn by the installation; the caller gives its name.',
        'method' => $__help_methods['createProject'],
        'parameters' => [
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The project\'s name: how it is listed and shown ("Name #id"). It also seeds the site\'s own texts (site.name and the texts built from it in the first language file), which the author edits from then on. Two projects may share a name.',
                'example' => 'My Website',
                'validation' => '1 to 60 characters once trimmed: free text, accents and spaces welcome, no control character'
            ],
            'language' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The project\'s first language, which becomes its default. If omitted, uses the installation\'s default language (getLanguageList returns it).',
                'validation' => 'A code in the installation\'s language list (getLanguageList returns it)'
            ],
            'switch_to' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Switch to this project after creation',
                'default' => false
            ]
        ],
        'example_post' => 'POST /management/createProject with body: {"name": "My Website", "language": "en", "switch_to": true} [HTTP 201 resource.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'resource.created',
            'message' => "Project 'My Website #k7m2p9xq4' created successfully",
            'data' => [
                'project' => 'k7m2p9xq4',
                'name' => 'My Website',
                'path' => '<secure>/projects/k7m2p9xq4',
                'default_language' => 'en',
                'owner_user_id' => 'usr_0123456789abcdef0123456789abcdef',
                'created' => true,
                'switched_to' => true
            ]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'No name, or a name that is empty once trimmed',
            '400.validation.invalid_length' => 'The name has more than 60 characters once trimmed',
            '400.validation.invalid_format' => 'The name holds a control character',
            '400.validation.unencodable' => 'The name is not valid UTF-8 text',
            '400.validation.invalid_type' => 'name or language is not a string',
            '400.validation.unsupported_language' => 'The code is not in the installation\'s language list (getLanguageList returns it)',
            '403.auth.forbidden' => 'The caller is not granted projects.create: as shipped, everyone signed in is',
            '500.server.directory_create_failed' => 'Failed to create project structure (no project folder could be made under a drawn id).',
            '500.server.file_write_failed' => 'Failed to create config.php. Failed to write the project name. Failed to create routes.php. Failed to initialise project membership.',
            '507.quota.storage_exceeded' => 'A storage quota is configured and the caller\'s projects are already over it, so no new project can be created. Nothing was written.'
        ],
        'notes' => 'The project\'s id is drawn, never chosen: nine characters, a lowercase letter first, then lowercase letters and digits, leaving out the ones easily misread when typed (0, o, 1, l, i); drawn again while it is taken. It is the project\'s folder, its /p/<projectId>/ address and the marker every project-scoped command takes, and it never changes. Where the installation gives each project\'s pages a host of their own, the id is a part of that host\'s name, which takes lowercase letters, digits and inner hyphens, a letter first: every id drawn is one. The name is stored with the project, in config/project.json, and is read wherever the project is shown; renameProject changes it. data.project is the id. Creates complete project structure: config.php, routes.php, templates/, translate/, etc., and an empty stylesheet. The home page, the menu and the footer start empty ([]: the visual editor shows each one\'s placeholder). The 404 page starts with its message: a heading (404.title), the sentence (404.message) and a link to the home page (404.backHome), texts written in English into the project\'s language file and default.json for the author to rewrite. A create that fails part-way removes what it wrote: no project folder is left behind.'
    ],

    'cloneProject' => [
        'description' => 'Duplicates a project as a new one: a new id, always drawn by the installation, and the name the caller gives. Every file is copied as it is except what belongs to the source - its backups, its build, its saved exports and its keys; the caller is the clone\'s sole owner.',
        'method' => $__help_methods['cloneProject'],
        'url_structure' => '/management/p/<projectId>/cloneProject',
        'parameters' => [
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The clone\'s name. Two projects may share a name. If omitted, uses the source\'s name or its id when it has no name.',
                'example' => 'My Website (copy)',
                'validation' => '1 to 60 characters once trimmed: free text, accents and spaces welcome, no control character'
            ],
            'source' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Echo-check only. The project cloned is ALWAYS the one in the URL marker (/management/p/<projectId>/cloneProject); this parameter cannot select a different one. Supply it and it must match the marker, or the call is refused with 400 project.mismatch.',
                'example' => 'k7m2p9xq4'
            ],
            'switch_to' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Point the caller\'s own editing target at the clone once it exists. This moves nothing but the caller\'s per-user selection — no installation-wide pointer changes, and every project is still edited, previewed and served at /p/<projectId>/.',
                'example' => true,
                'default' => false,
                'validation' => 'Read with a boolean filter, so true/false, 1/0 and the strings "true"/"false"/"on"/"yes" are all accepted; anything else reads as false.'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/cloneProject with body: {"name": "My Website (copy)"} [HTTP 201 resource.created] or {"name": "My Website (copy)", "switch_to": true} [HTTP 201 resource.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'resource.created',
            'message' => "Project 'My Website #k7m2p9xq4' cloned to 'My Website (copy) #h4w8tn3ra' successfully",
            'data' => [
                'project' => 'h4w8tn3ra',
                'name' => 'My Website (copy)',
                'source' => 'k7m2p9xq4',
                'path' => '<secure>/projects/h4w8tn3ra',
                'files_copied' => 25,
                'cloned' => true,
                'owner_user_id' => 'usr_0123456789abcdef0123456789abcdef',
                'switched_to' => false,
                'oauth_keys_not_copied' => ['github'],
                'api_keys_not_copied' => ['catalogue']
            ]
        ],
        'error_responses' => [
            '413.validation.size_limit_exceeded' => 'The copied cookie policy or its settings would exceed the file size cap.',
            '400.project.required' => 'No project targeted — use /management/p/<projectId>/cloneProject.',
            '403.auth.forbidden' => 'The caller is not granted project.data in the source project, or not granted projects.create: a clone is a new project',
            '400.project.mismatch' => 'A source in the request disagreed with the project in the URL.',
            '400.validation.missing_field' => 'name is empty once trimmed.',
            '400.validation.invalid_length' => 'name has more than 60 characters once trimmed.',
            '400.validation.invalid_format' => 'name holds a control character, or the marker names a project id that is not a valid project id.',
            '400.validation.unencodable' => 'name is not valid UTF-8 text.',
            '400.validation.invalid_type' => 'name is not a string.',
            '404.resource.not_found' => 'The source project folder does not exist.',
            '500.server.operation_failed' => 'No project folder could be made under a drawn id, or the recursive copy failed; anything already copied is removed first.',
            '500.server.file_write_failed' => 'The clone\'s name file could not be created. The whole clone is deleted rather than left half-made.',
            '507.quota.storage_exceeded' => 'A storage quota is configured and the clone would put the caller over it. A clone is a new project owned by the caller, so it is charged to the caller - as an import is - for everything it copies (the source without its backups). Checked before the clone exists; nothing was written.',
            '400.validation.unsafe_param' => 'A structure file of the source holds an attribute the write gate refuses (see editStructure). errors[0] names the file, the node and the attribute. Nothing is copied.'
        ],
        'notes' => 'A clone is a new project, so cloning takes the right to create one (createProject, the projects.create category) beside project.data in the source: without it, 403 auth.forbidden and nothing is copied. The copied Cookies page uses the new project id in its generated key cells. The copy keeps the authored page content and the recorded fingerprint for comparing settings. The clone does NOT inherit the source\'s people: the caller is its sole owner, nobody else belongs to it, nobody is invited, and joining is closed. A clone is an independent project — re-invite collaborators explicitly. The backups folder, the build (qs_build/) and the saved exports (exports/) are skipped: they belong to the source, so a clone starts with no backup history, no build and no saved export. The project\'s OAuth keys (data/oauth-secrets.json, both sets) are never copied either: the clone\'s callback addresses differ from the source\'s, so its sign-in needs keys registered for them, entered on its OAuth providers page; data.oauth_keys_not_copied lists the providers the source had keys for ([] when none), and the message says so when there are any. Nor are the keys of its APIs (data/api-keys.json): data.api_keys_not_copied lists the APIs the source had keys for, whose pages answer an error on the clone until their keys are entered on its APIs page. Any other file of data/ named for one of these two, such as a copy somebody kept beside it (api-keys.old.json), stays behind with them. Everything else, including config, templates, translations, the rest of data and public assets, is copied. A link inside the project is not followed: what it points to is not copied. The clone always gets a new id, drawn like createProject\'s (data.project); its name is stored in its config/project.json. The site itself is copied as it is: its translations, site.name included, are the source\'s. data.files_copied counts the files present in the clone after the copy. When a file of the source\'s keys cannot be read, the clone is made, keys_unreadable says why (closed or not_json), and the list it would have filled (oauth_keys_not_copied, api_keys_not_copied) is null.'
    ],
    
    'renameProject' => [
        'description' => 'Gives the targeted project a new name, in the project.ownership category: as shipped, its owner\'s alone. The name is how the project is listed and shown ("Name #id"); its id, folder and /p/<projectId>/ address never change.',
        'method' => $__help_methods['renameProject'],
        'url_structure' => '/management/p/<projectId>/renameProject',
        'parameters' => [
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The new name. Two projects may share a name: the id tells them apart.',
                'example' => 'My Website',
                'validation' => '1 to 60 characters once trimmed: free text, accents and spaces welcome, no control character'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/renameProject with body: {"name": "My Website"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => "Project #k7m2p9xq4 renamed to 'My Website'",
            'data' => [
                'project' => 'k7m2p9xq4',
                'name' => 'My Website',
                'previous_name' => 'My Site',
                'changed' => true
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/renameProject',
            '400.validation.missing_field' => 'No name, or a name that is empty once trimmed',
            '400.validation.invalid_length' => 'The name has more than 60 characters once trimmed',
            '400.validation.invalid_format' => 'The name holds a control character',
            '400.validation.unencodable' => 'The name is not valid UTF-8 text',
            '400.validation.invalid_type' => 'name is not a string',
            '403.auth.forbidden' => 'The caller is not granted project.ownership in this project',
            '404.resource.not_found' => 'Project not found',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'The name file could not be written',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'The name is stored with the project, in config/project.json, and read wherever the project is shown, so a rename reaches every list at once; no copy is kept anywhere else. It is the panel\'s label only: the site\'s own texts - the site.name translation visitors read - are not touched. data.previous_name is the name the project had (null when it had none, and was shown by its id). Sending the name the project already has writes nothing and answers changed=false. An export carries the name; a backup does not hold it and a restore does not change it.'
    ],

    'deleteProject' => [
        'description' => 'Permanently deletes a project and all its files, or nothing of it. Project-scoped, in a category of its own (project.delete): as shipped, its owner\'s alone. Authorized in the project the URL marker names (/management/p/<projectId>/deleteProject). The deleted project is always the marker project; a body "name" that disagrees is refused.',
        'method' => $__help_methods['deleteProject'],
        'parameters' => [
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Optional. If provided, MUST equal the project in the URL marker (defense-in-depth); the marker project is what gets deleted.'
            ],
            'confirm' => [
                'required' => true,
                'type' => 'boolean',
                'description' => 'Safety confirmation (must be true)',
                'validation' => 'Must be true to proceed'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteProject with body: {"name": "<projectId>", "confirm": true} [HTTP 200 resource.deleted]',
        'success_response' => [
            'status' => 200,
            'code' => 'resource.deleted',
            'message' => 'Project \'h4w8tn3ra\' deleted successfully',
            'data' => [
                'project' => 'h4w8tn3ra',
                'deleted' => true,
                'files_deleted' => 45,
                'directories_deleted' => 12,
                'size_freed' => '1.2 MB',
                'size_bytes' => 1258291,
                'log_files_purged' => 3
            ]
        ],
        'error_responses' => [
            '400.project.mismatch' => 'The body name does not match the targeted (URL marker) project',
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/deleteProject',
            '400.validation.confirmation_required' => 'Must set confirm=true',
            '403.auth.forbidden' => 'The caller is not granted project.delete in this project',
            '404.resource.not_found' => 'Project not found',
            '409.project.busy' => 'The project\'s folder could not be set aside: on Windows, one of its files is held open in another program; on any system, the web server may not write in the folder that holds the projects. Nothing was deleted and nothing changed. Try again once what uses it is closed (data.hint).',
            '400.validation.invalid_format' => 'Invalid project name.'
        ],
        'notes' => 'WARNING: This is permanent and cannot be undone. Use exportProject first to backup. A project is never left half deleted. Its folder is first set aside, by one rename, which is refused with 409 project.busy while a file inside is held open (Windows refuses such a rename; Linux does not): then nothing has happened. From that instant nobody reaches the project. The user interface is then given the project\'s name and who deletes it, when it keeps members, and told that the project is gone: it forgets who belonged to it; should that fail, the folder is put back whole and the answer is 500. Its files are removed last. A file that cannot be removed by then does not bring the project back: the answer is still 200, data.survived names it (a path in the project, 50 at most) and data.hint says who can remove it. With the shipped user interface, every member and everybody who was invited or had asked to join is left a deleted notice on their memberships page, where they dismiss it, so that the deletion is never mistaken for a refusal or a removal; it names the project, by its id for somebody who had only asked, who never saw its name. Whoever deletes it is left none, and somebody proposed and not validated yet is told nothing. The project\'s command log, its space measurement and the answers its pages kept from their sources go with it.'
    ],

    'listMembers' => [
        'description' => 'Who belongs to the project, the highest role first, and who waits: the invitations sent, the requests to join and the members\' proposals. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants). A person is named {user_id, name}, their display name and their public id; the name they sign in with never appears.',
        'method' => $__help_methods['listMembers'],
        'parameters' => [
            'start' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'How many rows of each list to skip. None are skipped when it is not sent.',
                'example' => 10
            ],
            'limit' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'The most rows of each list to answer, at least 1. The whole lists are answered when it is not sent.',
                'example' => 50
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/listMembers [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Members listed successfully',
            'data' => [
                'project' => 'h4w8tn3ra',
                'owner_user_id' => 'usr_...',
                'members' => [
                    ['user_id' => 'usr_...', 'name' => 'Dana', 'role' => 'owner', 'is_owner' => true, 'may' => []],
                    ['user_id' => 'usr_...', 'name' => 'Alice', 'role' => 'editor', 'is_owner' => false, 'may' => ['changeMemberRole', 'removeMember', 'transferOwnership']]
                ],
                'invitations' => [
                    ['user_id' => 'usr_...', 'name' => 'Bob', 'role' => 'developer', 'direction' => 'invite',
                     'invited_by' => ['user_id' => 'usr_...', 'name' => 'Dana'], 'at' => '2026-07-16', 'note' => 'welcome', 'may' => ['cancelInvitation']]
                ],
                'member_count' => 2,
                'invitation_count' => 1,
                'join_policy' => 'closed',
                'roles' => [
                    'grant' => ['admin', 'developer', 'designer', 'editor', 'viewer'],
                    'propose' => ['admin', 'developer', 'designer', 'editor', 'viewer'],
                    'keep' => ['admin', 'developer', 'designer', 'editor', 'viewer'],
                    'former' => 'admin'
                ]
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/listMembers',
            '400.validation.invalid_format' => 'start or limit is not a whole number, or limit is 0',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.members in this project',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent'
        ],
        'notes' => 'Somebody who waits has access to nothing. direction is invite for an invitation the person has not answered, request for what approveJoinRequest or denyJoinRequest answers: a request to join, whose invited_by is the person themselves, or a proposal, whose invited_by is the member who made it. An invitation that was a proposal also carries sponsored_by, who proposed them. note is there when one was written. may names, for each row, the member commands whose rule of rank the caller passes for that person: it is what a page may offer, never a permission, since each command also asks for its own category and checks again. roles are the roles the caller may choose among, the highest first: grant, to give (below their own); propose, to propose somebody for (at most their own); keep, what an owner may keep once the project is another\'s; former, the one of keep they keep when they name none. join_policy says whether anybody signed in may ask to join. start and limit cut each list the same way; the counts are always of the whole lists. Names are read as they are now, null for an account that no longer exists.'
    ],

    'inviteMember' => [
        'description' => 'Offers an existing account a place in the project. The person belongs to it once they accept (acceptInvitation), and the offer is checked again then: one whose author may no longer make it is void. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['inviteMember'],
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The person\'s user id, found by their display name at the account door (findPeople, where it is offered), or given by them',
                'example' => 'usr_a1b2c3d4e5f6...'
            ],
            'role' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The role offered, strictly below the caller\'s own: an admin offers up to developer, the owner up to admin',
                'example' => 'editor'
            ],
            'note' => [
                'required' => false,
                'type' => 'string',
                'description' => 'A word to the person (control characters stripped, the first 500 characters kept)'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/inviteMember with body: {"user_id": "usr_...", "role": "editor", "note": "Come help with the docs"} [HTTP 201 resource.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'resource.created',
            'message' => 'Invitation sent',
            'data' => [
                'project' => 'h4w8tn3ra',
                'user_id' => 'usr_...',
                'name' => 'Bob',
                'role' => 'editor',
                'at' => '2026-07-16'
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/inviteMember',
            '400.validation.missing_field' => 'user_id or role is missing',
            '400.validation.invalid_format' => 'user_id is no user id, role is none of the roles, or note is no text',
            '400.member.role_not_assignable' => 'The owner\'s role is never offered: transferOwnership gives it to a member',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.members in this project',
            '403.authz.insufficient_rank' => 'The role offered is not strictly below the one the caller holds when the invitation is written',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.user.not_found' => 'No account has this user id',
            '409.member.already_exists' => 'The person already belongs to the project',
            '409.invitation.already_pending' => 'The person already has an invitation (cancel it first to change the offer), a request to join or a proposal waiting (approve or deny it)',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'An invitation gives access to nothing until it is accepted. The person answers it themselves, with acceptInvitation or declineInvitation, or on their memberships page in the admin panel. The note is shown to them and recorded in no history: the command history says that one was sent.'
    ],

    'cancelInvitation' => [
        'description' => 'Takes back an invitation nobody has answered yet. The person is left no notice: nothing was decided against them. A request to join or a proposal is not one: answer it with approveJoinRequest or denyJoinRequest. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['cancelInvitation'],
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The invited person\'s user id'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/cancelInvitation with body: {"user_id": "usr_..."} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Invitation cancelled',
            'data' => ['project' => 'h4w8tn3ra', 'user_id' => 'usr_...', 'cancelled' => true]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/cancelInvitation',
            '400.validation.missing_field' => 'user_id is missing',
            '400.validation.invalid_format' => 'user_id is no user id',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.members in this project',
            '403.authz.insufficient_rank' => 'The role offered is not strictly below the caller\'s own',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.invitation.not_found' => 'No invitation waits for this person; a request to join or a proposal answers this too',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'Whoever outranks the role offered may cancel, not only whoever sent the invitation: the owner may cancel an admin\'s, an admin cannot cancel an offer of admin.'
    ],

    'changeMemberRole' => [
        'description' => 'Gives a member another role. The one they hold and the new one are both strictly below the caller\'s own: an admin neither touches another admin nor makes one. The owner\'s role changes by transferOwnership alone. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['changeMemberRole'],
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The member\'s user id'
            ],
            'role' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The new role, strictly below the caller\'s own',
                'example' => 'designer'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/changeMemberRole with body: {"user_id": "usr_...", "role": "designer"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Member role updated',
            'data' => [
                'project' => 'h4w8tn3ra',
                'user_id' => 'usr_...',
                'role' => 'designer',
                'previous_role' => 'editor',
                'role_changed' => true
            ],
            'note' => '200 operation.success: The member already holds this role. role_changed is false and nothing is written.'
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/changeMemberRole',
            '400.validation.missing_field' => 'user_id or role is missing',
            '400.validation.invalid_format' => 'user_id is no user id, or role is none of the roles',
            '400.member.role_not_assignable' => 'The owner\'s role is not given this way: use transferOwnership',
            '400.member.owner_immutable' => 'The owner\'s role changes by transferOwnership alone',
            '400.member.cannot_target_self' => 'Nobody changes their own role',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.members in this project',
            '403.authz.insufficient_rank' => 'The role they hold or the new one is not strictly below the caller\'s own',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.member.not_found' => 'The person does not belong to the project',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'The member is left a notice with both roles, who changed it and the day, on their memberships page in the admin panel, until they dismiss it: it is part of the change, both or neither. A second change before they dismiss it is told with the first, from the role they knew to the one they hold; a change back to the role they knew takes the notice away.'
    ],

    'removeMember' => [
        'description' => 'Takes a member whose role is strictly below the caller\'s own out of the project, at once. They are left a notice with the project\'s name, and the reason when one is given. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['removeMember'],
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The member\'s user id'
            ],
            'note' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The reason, shown to them (control characters stripped, the first 500 characters kept)'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/removeMember with body: {"user_id": "usr_...", "note": "project wrapped up"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Member removed',
            'data' => ['project' => 'h4w8tn3ra', 'user_id' => 'usr_...', 'removed' => true]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/removeMember',
            '400.validation.missing_field' => 'user_id is missing',
            '400.validation.invalid_format' => 'user_id is no user id, or note is no text',
            '400.member.owner_immutable' => 'The owner is not removed: the project is transferred first',
            '400.member.cannot_target_self' => 'Nobody removes themselves: a person leaves a project with leaveProject',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.members in this project',
            '403.authz.insufficient_rank' => 'The member\'s role is not strictly below the caller\'s own',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.member.not_found' => 'The person does not belong to the project',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'The next request of theirs in this project is refused; their other projects, and their session, are untouched. The reason is recorded in no history: the command history says that one was sent.'
    ],

    'transferOwnership' => [
        'description' => 'Makes a member the project\'s owner and gives the caller, who owned it, another role: one change, both or neither. The new owner already belongs to the project: invite them first. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['transferOwnership'],
        'destructive' => true,
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The new owner\'s user id: a member, whose account still exists'
            ],
            'confirm' => [
                'required' => true,
                'type' => 'boolean',
                'description' => 'Safety confirmation (must be true)',
                'validation' => 'Must be true to proceed'
            ],
            'old_owner_role' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The role the caller keeps, any below the owner\'s',
                'default' => 'admin'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/transferOwnership with body: {"user_id": "usr_...", "confirm": true, "old_owner_role": "developer"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Ownership transferred',
            'data' => [
                'project' => 'h4w8tn3ra',
                'new_owner' => ['user_id' => 'usr_...', 'name' => 'Alice'],
                'old_owner' => ['user_id' => 'usr_...', 'name' => 'Dana'],
                'old_owner_role' => 'developer',
                'transferred' => true
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/transferOwnership',
            '400.validation.missing_field' => 'user_id is missing',
            '400.validation.invalid_format' => 'user_id is no user id, confirm is neither true nor false, or old_owner_role is none of the roles',
            '400.validation.confirmation_required' => 'Must set confirm=true',
            '400.member.role_not_assignable' => 'old_owner_role must be below the owner\'s',
            '400.member.not_a_member' => 'The new owner must already belong to the project',
            '400.member.cannot_target_self' => 'The caller named themselves',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.ownership in this project',
            '403.authz.insufficient_rank' => 'The caller does not own the project when the change is written',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.user.not_found' => 'No account has this user id',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'Both people still belong to the project. The new owner is left a notice, with their former role and who handed the project over; the former owner, who chose the role they keep, is told nothing, and a notice of a role changed that still waited for them goes. Only the new owner can transfer the project back.'
    ],









    'proposeMember' => [
        'description' => 'Vouches for somebody, for a role at most the caller\'s own: as shipped, any member may. The person is told nothing, and is given nothing, until somebody who manages the members approves the proposal (approveJoinRequest). The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['proposeMember'],
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The person\'s user id, found by their display name at the account door (findPeople, where it is offered), or given by them'
            ],
            'role' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The role proposed, at most the caller\'s own: a viewer proposes viewers, an editor up to editors',
                'example' => 'editor'
            ],
            'note' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Why this person (control characters stripped, the first 500 characters kept)'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/proposeMember with body: {"user_id": "usr_...", "role": "editor", "note": "My colleague, who runs our content"} [HTTP 201 resource.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'resource.created',
            'message' => 'Proposal recorded — somebody who manages the project\'s members must validate it before the person is invited',
            'data' => ['project' => 'h4w8tn3ra', 'user_id' => 'usr_...', 'name' => 'Carol', 'role' => 'editor', 'at' => '2026-07-17', 'proposed' => true]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/proposeMember',
            '400.validation.missing_field' => 'user_id, role or note is missing',
            '400.validation.invalid_format' => 'user_id is no user id, role is none of the roles, or note is no text',
            '400.member.role_not_assignable' => 'The owner\'s role is never proposed',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.propose in this project',
            '403.authz.insufficient_rank' => 'The role proposed is above the caller\'s own, or the caller belongs to the project no more when the proposal is written',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.user.not_found' => 'No account has this user id',
            '409.member.already_exists' => 'The person already belongs to the project',
            '409.invitation.already_pending' => 'An invitation, a request to join or a proposal already waits for this person in the project',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'The join policy does not stop a proposal: it closes the door somebody outside knocks at. Approved, a proposal becomes an invitation from whoever approved it, which names the caller as sponsored_by and which the person then accepts or declines. Refused, whoever made it is left a notice with the reason. Whoever made a proposal follows it with listMyProposals and takes it back with withdrawRequest. The note is shown to whoever may answer the proposal and recorded in no history.'
    ],

    'approveJoinRequest' => [
        'description' => 'Says yes to a request to join, or to a member\'s proposal, for the role it holds or for another the caller names. A person who asked belongs to the project at once; a person who was proposed is sent an invitation, which they answer themselves. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['approveJoinRequest'],
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The person\'s user id (listMembers, a row whose direction is request)'
            ],
            'role' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The role to give, strictly below the caller\'s own. The role the request holds when it is not sent: the lowest for a request to join, the one proposed for a proposal.',
                'example' => 'editor'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/approveJoinRequest with body: {"user_id": "usr_...", "role": "editor"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Request approved — the requester is now a member',
            'data' => [
                'project' => 'h4w8tn3ra',
                'user_id' => 'usr_...',
                'name' => 'Carol',
                'role' => 'editor',
                'approved' => true,
                'joined' => true
            ],
            'note' => '200 operation.success: A proposal became an invitation. joined is false, and converted_to_invitation is there, true.'
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/approveJoinRequest',
            '400.validation.missing_field' => 'user_id is missing',
            '400.validation.invalid_format' => 'user_id is no user id, or role is none of the roles',
            '400.member.role_not_assignable' => 'The owner\'s role is not given this way: use transferOwnership',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.members in this project',
            '403.authz.insufficient_rank' => 'The role to give is not strictly below the one the caller holds when the approval is written',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.request.not_found' => 'No request to join and no proposal waits for this person; an invitation is answered by the person invited',
            '409.request.void' => 'The person\'s account is gone, or whoever proposed them left the project: the request was taken away and nothing was given',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'The person who asked is left a notice that names the role given, which may be another than the one asked for, on their memberships page in the admin panel, until they dismiss it. A proposal leaves none: the invitation it became is the news.'
    ],

    'denyJoinRequest' => [
        'description' => 'Says no to a request to join, or to a member\'s proposal, with the reason. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['denyJoinRequest'],
        'parameters' => [
            'user_id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The person\'s user id (listMembers, a row whose direction is request)'
            ],
            'note' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The reason (control characters stripped, the first 500 characters kept)'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/denyJoinRequest with body: {"user_id": "usr_...", "note": "Team is full this quarter"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Join request denied',
            'data' => ['project' => 'h4w8tn3ra', 'user_id' => 'usr_...', 'denied' => true]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/denyJoinRequest',
            '400.validation.missing_field' => 'user_id or note is missing',
            '400.validation.invalid_format' => 'user_id is no user id, or note is no text',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.members in this project',
            '403.authz.insufficient_rank' => 'The role asked for is not strictly below the caller\'s own: nobody refuses what they could not give',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.request.not_found' => 'No request to join and no proposal waits for this person',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'A person who asked is left a notice with the reason, by the project\'s id, whose name they were never shown; they may ask again once they dismissed it. A person who was proposed was told of nothing, and still isn\'t: whoever proposed them is left the notice, with the person and the reason, unless they refuse it themselves or belong to the project no more. The notice is part of the refusal, both or neither. The reason is in no history: the command history says that one was sent.'
    ],

    'setJoinPolicy' => [
        'description' => 'Opens the project to requests to join, or closes it. Somebody outside asks by the project\'s id, with requestToJoin or in the admin panel. A project is closed until it is opened. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['setJoinPolicy'],
        'parameters' => [
            'policy' => [
                'required' => true,
                'type' => 'string',
                'description' => 'open or closed',
                'example' => 'open'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/setJoinPolicy with body: {"policy": "open"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Join policy set to \'open\'',
            'data' => [
                'project' => 'h4w8tn3ra',
                'join_policy' => 'open',
                'previous' => 'closed',
                'changed' => true,
                'note' => '(an open policy only) what an open policy lets anybody learn'
            ],
            'note' => '200 operation.success: The policy is already the one sent. changed is false and nothing is written.'
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/setJoinPolicy',
            '400.validation.missing_field' => 'policy is missing',
            '400.validation.invalid_format' => 'policy is neither open nor closed',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.settings in this project',
            '403.authz.insufficient_rank' => 'The caller belongs to the project no more when the change is written',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'Open, anybody signed in who knows or guesses the project\'s id may ask to join, and learns by it that the project exists. Closed, the project answers them as one that does not exist. Closing leaves the requests that already wait, and never stops an invitation or a member\'s proposal.'
    ],

    'getProjectRoster' => [
        'description' => 'Who belongs to the project, the highest role first: what every member may read of the others, as shipped. Nothing in it says who waits, which is listMembers\'. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['getProjectRoster'],
        'parameters' => [
            'start' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'How many rows of each list to skip. None are skipped when it is not sent.',
                'example' => 10
            ],
            'limit' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'The most rows of each list to answer, at least 1. The whole lists are answered when it is not sent.',
                'example' => 50
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getProjectRoster [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Roster listed successfully',
            'data' => [
                'project' => 'h4w8tn3ra',
                'members' => [
                    ['user_id' => 'usr_...', 'name' => 'Dana', 'role' => 'owner', 'is_owner' => true, 'may' => []],
                    ['user_id' => 'usr_...', 'name' => 'Alice', 'role' => 'editor', 'is_owner' => false, 'may' => ['changeMemberRole', 'removeMember', 'transferOwnership']]
                ],
                'member_count' => 2,
                'join_policy' => 'closed',
                'roles' => [
                    'grant' => ['admin', 'developer', 'designer', 'editor', 'viewer'],
                    'propose' => ['admin', 'developer', 'designer', 'editor', 'viewer'],
                    'keep' => ['admin', 'developer', 'designer', 'editor', 'viewer'],
                    'former' => 'admin'
                ]
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/getProjectRoster',
            '400.validation.invalid_format' => 'start or limit is not a whole number, or limit is 0',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '403.auth.forbidden' => 'The caller is not granted project.roster in this project',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent'
        ],
        'notes' => 'A row has the shape of listMembers\'. may names, for each row, the member commands whose rule of rank the caller passes for that person: it is what a page may offer, never a permission, since each command also asks for its own category and checks again. roles are the roles the caller may choose among, the highest first: grant, to give (below their own); propose, to propose somebody for (at most their own); keep, what an owner may keep once the project is another\'s; former, the one of keep they keep when they name none. join_policy says whether anybody signed in may ask to join. start and limit cut each list the same way; the counts are always of the whole lists. Names are read as they are now, null for an account that no longer exists.'
    ],


    'listMyMemberships' => [
        'description' => 'What the caller belongs to: each of their projects with their role in it, how much waits for them, and the projects where somebody waits and they may read who. listProjects says what the projects are. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['listMyMemberships'],
        'parameters' => [
            'start' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'How many rows of each list to skip. None are skipped when it is not sent.',
                'example' => 10
            ],
            'limit' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'The most rows of each list to answer, at least 1. The whole lists are answered when it is not sent.',
                'example' => 50
            ]
        ],
        'example_get' => 'GET /management/listMyMemberships [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Memberships listed successfully',
            'data' => [
                'memberships' => [
                    ['project' => 'h4w8tn3ra', 'role' => 'owner', 'is_owner' => true, 'since' => '2026-07-01'],
                    ['project' => 'k7m2p9xq4', 'role' => 'editor', 'is_owner' => false, 'since' => '2026-07-16']
                ],
                'to_decide' => [
                    ['project' => 'h4w8tn3ra', 'requests' => 2]
                ],
                'counts' => ['memberships' => 2, 'invitations' => 1, 'requests' => 0, 'notices' => 1, 'to_decide' => 2]
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_format' => 'start or limit is not a whole number, or limit is 0',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent'
        ],
        'notes' => 'since is the day they joined, null when it was not kept. to_decide holds the projects whose role grants the caller who waits (project.members, as shipped) and where somebody does: requests counts the requests to join and the proposals there. counts are always of the whole lists, whatever start and limit are: memberships, those of listMyInvitations, and in to_decide everybody who waits, in all the projects together. A role is shown, never a permission: each command asks for its own category.'
    ],

    'listMyInvitations' => [
        'description' => 'What waits for the caller: the invitations they may accept or decline, their own requests to join that nobody answered yet, and their notices, which say what others decided about them. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['listMyInvitations'],
        'parameters' => [
            'start' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'How many rows of each list to skip. None are skipped when it is not sent.',
                'example' => 10
            ],
            'limit' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'The most rows of each list to answer, at least 1. The whole lists are answered when it is not sent.',
                'example' => 50
            ]
        ],
        'example_get' => 'GET /management/listMyInvitations [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Invitations listed successfully',
            'data' => [
                'invitations' => [
                    ['project' => 'h4w8tn3ra', 'project_name' => 'My Website', 'role' => 'editor', 'at' => '2026-07-16', 'note' => 'welcome', 'invited_by' => ['user_id' => 'usr_...', 'name' => 'Dana']]
                ],
                'requests' => [
                    ['project' => 'k7m2p9xq4', 'project_name' => 'k7m2p9xq4', 'role' => 'viewer', 'at' => '2026-07-17', 'note' => 'I write the articles']
                ],
                'notices' => [
                    ['project' => 'r3v6c2zd8', 'project_name' => 'Old Shop', 'status' => 'removed', 'at' => '2026-07-12', 'note' => 'project wrapped up'],
                    ['project' => 'b5n9s2wf7', 'status' => 'proposal_refused', 'user' => ['user_id' => 'usr_...', 'name' => 'Carol'], 'at' => '2026-07-18', 'note' => 'Team is full this quarter']
                ],
                'invitation_count' => 1,
                'request_count' => 1,
                'notice_count' => 2
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_format' => 'start or limit is not a whole number, or limit is 0',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent'
        ],
        'notes' => 'An invitation that was a proposal also carries sponsored_by, who proposed the caller. note is there when one was written. A notice\'s status is refused (a request to join, with the reason), removed (from the project), deleted (the project), approved (a request to join, with the role given), role_changed (from, to, and by, who changed it) or proposal_refused (somebody the caller had proposed, user, with the reason: one notice for each person). It waits until dismissNotice takes it away; a member\'s notices go with the membership. project_name is there for a project the caller does not belong to: the name it had when the invitation or the notice was written, or its id where they were never shown the name. A proposal about the caller that nobody validated yet is not listed: they are told nothing of it. The counts are always of the whole lists.'
    ],

    'listMyProposals' => [
        'description' => 'The proposals the caller made (proposeMember) that still wait, in the projects they belong to. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['listMyProposals'],
        'parameters' => [
            'start' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'How many rows of each list to skip. None are skipped when it is not sent.',
                'example' => 10
            ],
            'limit' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'The most rows of each list to answer, at least 1. The whole lists are answered when it is not sent.',
                'example' => 50
            ]
        ],
        'example_get' => 'GET /management/listMyProposals [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Proposals listed successfully',
            'data' => [
                'proposals' => [
                    ['project' => 'h4w8tn3ra', 'user' => ['user_id' => 'usr_...', 'name' => 'Carol'], 'role' => 'editor', 'status' => 'pending_validation', 'at' => '2026-07-17', 'note' => 'My colleague, who runs our content']
                ],
                'proposal_count' => 1
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_format' => 'start or limit is not a whole number, or limit is 0',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent'
        ],
        'notes' => 'status is pending_validation while nobody answered the proposal, awaiting_answer once it became an invitation the person has not answered. One that is listed no more was answered, by the person or by the project, or taken back; a refusal alone leaves a notice, with the reason (listMyInvitations, proposal_refused). proposal_count is always of the whole list.'
    ],

    'acceptInvitation' => [
        'description' => 'Accepts an invitation: the caller belongs to the project from then on, with the role it offered. The offer is checked again at that moment. Share a project only with people you trust: whoever can change its pages could act in your name when you open them. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['acceptInvitation'],
        'parameters' => [
            'project' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The project\'s id, with or without the # it is shown with',
                'example' => 'h4w8tn3ra'
            ]
        ],
        'example_post' => 'POST /management/acceptInvitation with body: {"project": "h4w8tn3ra"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Invitation accepted — welcome aboard',
            'data' => ['project' => 'h4w8tn3ra', 'role' => 'editor', 'joined' => true],
            'note' => '200 operation.success: The caller belongs to the project already. already_member is there, true, and nothing is written.'
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'project is missing',
            '400.validation.invalid_format' => 'project has not the shape of a project\'s id',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.invitation.not_found' => 'No invitation waits for the caller in this project; a project that does not exist answers this too',
            '409.invitation.void' => 'Whoever sent the invitation left the project, or their role is no longer above the one offered: the invitation was taken away and nothing was given',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'The project\'s own commands then answer the caller as the role grants. A line is written in the security trail.'
    ],

    'declineInvitation' => [
        'description' => 'Declines an invitation: it is taken away, and only another invitation brings it back. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['declineInvitation'],
        'destructive' => true,
        'parameters' => [
            'project' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The project\'s id, with or without the # it is shown with',
                'example' => 'h4w8tn3ra'
            ]
        ],
        'example_post' => 'POST /management/declineInvitation with body: {"project": "h4w8tn3ra"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Invitation declined',
            'data' => ['project' => 'h4w8tn3ra', 'declined' => true]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'project is missing',
            '400.validation.invalid_format' => 'project has not the shape of a project\'s id',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.invitation.not_found' => 'No invitation waits for the caller in this project; a project that does not exist answers this too',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'Nobody is left a notice: whoever sent the invitation no longer sees it wait. A line is written in the security trail.'
    ],

    'leaveProject' => [
        'description' => 'Takes the caller out of a project they belong to, at once. They come back by an invitation or by a request somebody approves. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['leaveProject'],
        'destructive' => true,
        'parameters' => [
            'project' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The project\'s id, with or without the # it is shown with',
                'example' => 'h4w8tn3ra'
            ]
        ],
        'example_delete' => 'DELETE /management/leaveProject with body: {"project": "h4w8tn3ra"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'You left the project',
            'data' => ['project' => 'h4w8tn3ra', 'left' => true]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'project is missing',
            '400.validation.invalid_format' => 'project has not the shape of a project\'s id',
            '400.member.owner_immutable' => 'The project\'s owner cannot leave it: transferOwnership or deleteProject first',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.member.not_found' => 'The caller does not belong to this project; a project that does not exist answers this too',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'Nobody is left a notice, and the notices the caller had as a member go. A line is written in the security trail.'
    ],

    'requestToJoin' => [
        'description' => 'Asks to join a project that is open to requests (setJoinPolicy), for the lowest role. Whoever manages its members answers with approveJoinRequest, which may give another role, or denyJoinRequest. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['requestToJoin'],
        'parameters' => [
            'project' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The project\'s id, with or without the # it is shown with',
                'example' => 'h4w8tn3ra'
            ],
            'note' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Why the caller asks (control characters stripped, the first 500 characters kept)',
                'example' => 'I write the articles'
            ]
        ],
        'example_post' => 'POST /management/requestToJoin with body: {"project": "h4w8tn3ra", "note": "I write the articles"} [HTTP 201 resource.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'resource.created',
            'message' => 'Join request sent — somebody who manages the project\'s members will answer it',
            'data' => ['project' => 'h4w8tn3ra', 'role' => 'viewer', 'requested' => true, 'at' => '2026-07-17']
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'project or note is missing',
            '400.validation.invalid_format' => 'project has not the shape of a project\'s id, or note is no text',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.join.unavailable' => 'The project takes no request to join; a project that does not exist answers this too',
            '404.user.not_found' => 'The caller\'s account was deleted while the request ran',
            '409.member.already_exists' => 'The caller already belongs to the project',
            '409.invitation.already_pending' => 'An invitation already waits for the caller there: accept it or decline it',
            '409.request.already_pending' => 'A request of theirs already waits there: withdrawRequest takes it back',
            '409.request.notice_pending' => 'A notice that they were refused or removed there still waits: dismissNotice first',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'The answer to a request is a notice, listed by listMyInvitations. The note is shown to whoever may answer and recorded in no history. Somebody a member had proposed there and who asks for themselves takes the proposal\'s place.'
    ],

    'withdrawRequest' => [
        'description' => 'Takes back what the caller asked for and nobody answered yet: their own request to join or, with user_id, their proposal of that person. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['withdrawRequest'],
        'parameters' => [
            'project' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The project\'s id, with or without the # it is shown with',
                'example' => 'h4w8tn3ra'
            ],
            'user_id' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The person the caller had proposed (listMyProposals). The caller\'s own request to join when it is not sent.',
                'example' => 'usr_a1b2c3d4e5f6...'
            ]
        ],
        'example_delete' => 'DELETE /management/withdrawRequest with body: {"project": "h4w8tn3ra"} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Join request withdrawn',
            'data' => ['project' => 'h4w8tn3ra', 'user_id' => 'usr_...', 'withdrawn' => true]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'project is missing',
            '400.validation.invalid_format' => 'project has not the shape of a project\'s id, or user_id is no user id',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.request.not_found' => 'No such request or proposal of the caller\'s waits there; another member\'s proposal, one that became an invitation and a project that does not exist answer this too',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'user_id in the answer is whose request it was: the caller\'s own id, or the person proposed. Nobody is left a notice.'
    ],

    'dismissNotice' => [
        'description' => 'Takes away the caller\'s notices about a project: the one named or, with none named, every one. Where they stand in the project never moves. The answer is the installation\'s user interface\'s: the rules, the data and the codes given here are the shipped one\'s (authentication.role_system says what each role grants).',
        'method' => $__help_methods['dismissNotice'],
        'parameters' => [
            'project' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The project\'s id, with or without the # it is shown with',
                'example' => 'h4w8tn3ra'
            ],
            'notice' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The kind of the notice, as its status says (listMyInvitations): refused, removed, deleted, approved, role_changed or proposal_refused. Every notice about the project when it is not sent.',
                'example' => 'approved'
            ],
            'user_id' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'With notice proposal_refused, and then required: the person who had been proposed. Taken with no other.',
                'example' => 'usr_a1b2c3d4e5f6...'
            ]
        ],
        'example_delete' => 'DELETE /management/dismissNotice with body: {"project": "h4w8tn3ra", "notice": "proposal_refused", "user_id": "usr_..."} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Notice dismissed',
            'data' => ['project' => 'h4w8tn3ra', 'dismissed' => true, 'notices' => ['proposal_refused']]
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'project is missing, or user_id with the notice proposal_refused',
            '400.validation.invalid_format' => 'project has not the shape of a project\'s id, notice is none of the kinds, or user_id is no user id or was sent without the notice proposal_refused',
            '400.notice.not_dismissable' => 'No notice waits there and the caller belongs to the project, is invited or asked to join: data.status says which. Leaving, declining or withdrawing ends that, never a dismissal.',
            '401.auth.required' => 'The command could not resolve the caller to a user. Over HTTP the dispatcher refuses a request from nobody first with 401 auth.unauthorized, and the command reads the answer the dispatcher read, so this is reached only when the command is executed in-process with no caller.',
            '404.memberships.not_kept' => 'This installation\'s user interface keeps no members: every member command answers this, whatever was sent',
            '404.notice.not_found' => 'No such notice waits for the caller about this project',
            '500.server.file_write_failed' => 'The change could not be saved. Nothing was changed; the same request may pass a moment later.'
        ],
        'notes' => 'A refused or a removed notice is dismissed before the caller asks to join that project again. notices in the answer are the kinds that went, each once.'
    ],

    'exportProject' => [
        'description' => 'Exports the targeted project as a ZIP. Streams the archive by default; set save=true to store it in the project\'s exports folder and get a download URL instead.',
        'method' => $__help_methods['exportProject'],
        'parameters' => [
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Optional echo of the project in the URL marker. It does NOT select what gets exported - the marker does. A value that disagrees with the marker is refused with 400 project.mismatch. Accepts `project` as an alias.',
                'alias' => 'project'
            ],
            'include_public' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Include the project\'s public folder (assets and style) in the archive',
                'default' => true
            ],
            'save' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'false (default): stream the ZIP bytes straight back as the response body - no JSON envelope, nothing stored. true: write the archive into <secure>/projects/<id>/exports/ and return the JSON envelope below with a download_url.',
                'default' => false
            ],
            'include_secrets' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Carry the project\'s build keys as they are: OAuth\'s as data/oauth-secrets.json, its APIs\' as data/api-keys.json, each API key with the one server it was saved for. Somebody who may set neither kind (setOAuthCredentials, setApiKey) may not ask, nor may somebody who may set one kind when the project holds build keys of the other: 403 before any work. Without it the archive carries no key at all. The preview keys never travel: they are this installation\'s.',
                'default' => false
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/exportProject (streams the ZIP) [HTTP 200 application/zip] or POST /management/p/<projectId>/exportProject with body: {"save": true, "include_public": false} (stores it, returns JSON) [HTTP 200 resource.exported]',
        'success_response' => [
            'status' => 200,
            'code' => 'resource.exported',
            'message' => "Project 'h4w8tn3ra' exported and saved",
            'note' => 'This envelope is returned ONLY when save=true. With the default save=false the response body is the raw ZIP stream.',
            'data' => [
                'project' => 'h4w8tn3ra',
                'filename' => 'h4w8tn3ra_export_20250120_143022.zip',
                'path' => '<secure>/projects/h4w8tn3ra/exports/h4w8tn3ra_export_20250120_143022.zip',
                'size' => '2.1 MB',
                'size_bytes' => 2202009,
                'files_count' => 148,
                'directories_count' => 21,
                'original_size' => '6.4 MB',
                'download_url' => '/management/p/h4w8tn3ra/downloadExport?file=h4w8tn3ra_export_20250120_143022.zip',
                'format' => 'v2.0-secure',
                'note' => 'Secure format: PHP files excluded, will be rebuilt on import'
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/exportProject',
            '400.project.mismatch' => 'A name/project in the request disagreed with the project in the URL',
            '400.validation.invalid_format' => 'The targeted project id is not a valid project name',
            '403.auth.forbidden' => 'include_secrets was asked for by someone who may set neither the project\'s OAuth keys (setOAuthCredentials) nor its API keys (setApiKey), or may set one kind while the project holds build keys of the other (data.kinds); nothing was exported',
            '404.resource.not_found' => 'Project not found',
            '500.server.missing_extension' => 'PHP has no ZIP extension on this server. data names the extension.',
            '500.server.zip_create_failed' => 'Could not create the archive',
            '500.server.zip_error' => 'The archive failed to finalise',
            '500.server.file_read_failed' => 'save=false, but the finished archive could not be read to stream it. Or, with include_secrets, a file of the project\'s keys is there and could not be read: nothing was exported (on any system but Windows the code is 500 server.data_folder_closed, and data.folders names the folder)',
            '500.server.invalid_json' => 'With include_secrets: a file of the project\'s keys is not a JSON object, so the keys it holds cannot be read. Nothing was exported.',
            '500.server.move_failed' => 'save=true, but the archive could not be written into the exports folder',
            '507.quota.storage_exceeded' => 'save=true and a storage quota is configured: keeping the archive would put the project owner over it, counting the archive less the oldest one the five-export limit drops for it. The archive was not kept. A streamed export (save=false) is never charged: it lives in the system\'s temporary folder for the download only.'
        ],
        'notes' => 'Project-scoped: the exported project is the one in the URL marker; a name/project in the request is optional and must match. Export format v2.0-secure - PHP files are NOT included, they are rebuilt from JSON on import. The archive carries the project\'s settings (languages, theme mode, favicon and build size limit; whether the site is multilingual follows from its languages) and the routes as config.json and routes.json, config/*.json (its name file, config/project.json, among them), its page, component, menu and footer structures, its own snippets, its translations and data, and - unless include_public=false - public/assets and public/style. Its data never includes a file of the project\'s keys as it is, nor what a write left beside one, nor any other file of data/ named for one, such as a copy somebody kept (api-keys.old.json): without include_secrets no key travels, and with it data/oauth-secrets.json and data/api-keys.json hold the build keys alone (an import writes them into the new project as they are). A saved archive that holds keys downloads only for someone who may set each kind it holds (downloadExport). A link is never followed: a folder the export reads that is a link, or is reached through one, is left out, and so is a link inside one - an archive carries the project\'s own files, nothing a link reaches elsewhere. It never carries builds, backups or earlier exports, and says nothing of who belongs to the project. Its config.json always names the project\'s languages: its list, or, when its configuration lists none, its default language (en when it has none either), because an import refuses an archive that names no language. Every archive is built in the system\'s temporary folder, in a file of its own that only the server\'s account can read, and removed however the request ends: once streamed or saved, when the client cuts the stream, and when the request stops on an error. Saved exports live in that project\'s own folder (<secure>/projects/<id>/exports/), readable by the server\'s account only, are named <id>_export_<date>_<time>.zip - a second archive saved in the same second takes _2, then _3 and so on, so one never replaces another (the name is claimed before the archive is moved into the folder) -, are auto-cleaned (keeps the last 5: the oldest by modification time, then by name within one second), and are reachable only through their own project\'s marker via downloadExport.'
    ],
    
    'importProject' => [
        'description' => 'Imports a project from an uploaded ZIP file',
        'method' => $__help_methods['importProject'],
        'content_type' => 'multipart/form-data',
        'parameters' => [
            'file' => [
                'required' => true,
                'type' => 'file',
                'description' => 'ZIP file containing project',
                'validation' => 'Must be a valid ZIP containing a project folder identified by config.json, routes.json, or templates/model/json/. The folder must hold config.json, with LANGUAGES_SUPPORTED listing the project\'s languages (see notes)'
            ],
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The new project\'s name. Two projects may share a name. If omitted, uses the name in the archive\'s config/project.json or the project folder\'s name, whichever first follows the naming rule.',
                'validation' => '1 to 60 characters once trimmed: free text, accents and spaces welcome, no control character'
            ],
            'switch_to' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Switch to imported project',
                'default' => false
            ]
        ],
        'example_post' => 'POST /management/importProject (multipart/form-data with file) [HTTP 201 resource.imported]',
        'success_response' => [
            'status' => 201,
            'code' => 'resource.imported',
            'message' => "Project 'My Website #h4w8tn3ra' imported successfully (secure rebuild)",
            'data' => [
                'project' => 'h4w8tn3ra',
                'name' => 'My Website',
                'path' => '<secure>/projects/h4w8tn3ra',
                'imported' => true,
                'source_file' => 'site.zip',
                'files_count' => 45,
                'directories_count' => 21,
                'total_size' => '6.4 MB',
                'routes_count' => 5,
                'languages' => ['en', 'fr'],
                'switched_to' => true,
                'security' => [
                    'format' => 'v2.0-secure',
                    'php_rebuilt_from_json' => true,
                    'skipped_unsafe_paths' => 0,
                    'skipped_unsafe' => [],
                    'skipped_disallowed_files' => 1,
                    'skipped_disallowed' => ['public/assets/logo.png (content is not a valid .png (signature mismatch))'],
                    'membership' => 'importer set as sole owner, whatever the archive holds'
                ],
                'rebuild_stats' => [
                    'config_rebuilt' => true,
                    'routes_rebuilt' => true,
                    'pages_rebuilt' => 5,
                    'menu_rebuilt' => true,
                    'footer_rebuilt' => true
                ],
                'owner_user_id' => 'usr_0123456789abcdef0123456789abcdef'
            ]
        ],
        'notes' => 'A valid project.id in export_info.json lets import update the copied Cookies page key cells to the new id. If that field is missing or invalid the page is copied as it came. Cookie setBy values are checked for form. A setter without an outside-server declaration is allowed. An archive is untrusted input. Entries are accepted against an extension ALLOWLIST and each one is checked so its content matches what its name claims (magic bytes for binary formats, valid JSON for .json, no PHP opening tag in a text file a web server could serve, sanitisation for SVG, and for a .css file the stylesheet scan every CSS writer runs — see editStyles). A refused entry is skipped and listed in security.skipped_disallowed with the reason, and the rest of the archive still imports — except an entry whose name is not a clean path or names a page or a component as no command could, a file the site reads and a stylesheet, which refuse the whole archive (next notes). security.skipped_unsafe lists entries whose folder the filesystem would not create. Every entry in the project folder must have a clean relative path as its name: not absolute, no empty segment (two slashes in a row), no . or .. segment, no segment ending in a dot or a space, and config.json, routes.json, config/project.json and the folders config/, translate/, data/, snippets/, public/ and templates/model/json/ spelled exactly so, in lowercase (CONFIG.JSON or Templates/ is refused). One that does not refuses the WHOLE archive with 400 and nothing is created, because another spelling of a path can land on a real file without being recognised as it, and a name the engine reads would import differently on a system that tells case apart. Entries outside the project folder are ignored. The files the site reads are checked before the project is created: config.json and routes.json at the project root, any .json file under config/, translate/ or data/, and every structure file — any .json file under templates/model/json/ or snippets/. Each must be readable, parse as a JSON array or object and pass the content check, and a structure file must also carry no unsafe attribute, blocked tag or invalid component reference. In data/route-resolvers.json only data resolvers may specify delivery, and its value must be server or browser. Every setting in config.json must be a value the command that writes it would accept: every language is in this installation\'s language list (getLanguageList), the default language is one of the listed ones, the flags are true or false, the theme default is light, dark or system, the favicon is an image under /assets/images/ with a favicon extension, and the build size limit, which no command writes, is a positive whole number. Language names are not imported: a project stores codes only, and names come from the installation\'s list. The first one that fails refuses the WHOLE archive with 400 and nothing is created, because importing the rest would leave a route whose page is missing, a language showing raw keys, or settings and routes replaced by the defaults. A file at a hidden path is not one of them: the import never writes a hidden path. An archive names its languages: config.json at the project root, with LANGUAGES_SUPPORTED. An archive with no config.json is refused WHOLE with 400 (reason missing_file, errors[0].file config.json), and so is one whose config.json has no LANGUAGES_SUPPORTED, an empty {} included (reason invalid_setting, errors[0].value LANGUAGES_SUPPORTED); nothing is created. An import never chooses a project\'s languages. A LANGUAGE_DEFAULT the archive leaves out is the first language of its list. Every stylesheet — any .css entry not at a hidden path — is checked before the project is created too. One that cannot be read, opens a PHP block, or fails the stylesheet scan every CSS writer runs (see editStyles) refuses the WHOLE archive with 400 (reason disallowed_content) and nothing is created: a project imported without its stylesheet would be a site with its styling missing, and a stylesheet the editor refuses cannot arrive by archive either. The files the site reads may show a PHP opening tag in their text — a page that displays PHP code, say. No web server serves them, and the engine writes their values into generated PHP only as string literals. Every other text file keeps the rule. Archive resource limits are enforced from the ZIP headers before anything is extracted: entry count, total and per-entry uncompressed size, and per-entry compression ratio. Exceeding any of them returns 413 and writes nothing. The permitted extensions and the limits can be changed by copying <secure>/management/config/import-policy.php.example to import-policy.php. PHP is never imported. config.php and routes.php are rebuilt from the archive JSON, and nothing in an archive says who belongs to the project — the importer becomes its sole owner. The storage registry (data/storage.json) takes only what a command could write: every item is checked by the rule addStorageItem applies, and one that breaks it refuses the WHOLE archive with 400 (reason invalid_storage_item). The social values (data/social-preview.json) take only what setSocialPreview could write: its two parts (site, pages), the fields of each and the shape of every value, a page named as a route; one that breaks it refuses the WHOLE archive with 400 (reason invalid_social_value). A page or a picture the archive no longer holds is accepted: it writes no tag. A file of keys the archive carries (data/oauth-secrets.json, data/api-keys.json, each written as it is) is made readable by the server\'s account only; an API key it holds goes to the one server it was saved for and to no other, whatever address the archive gives the API. The imported project always gets a new id, drawn like createProject\'s (data.project): an archive never brings its id, so an import can neither take an id in use nor replace an existing project. Its name is the one sent, else the archive\'s own (the name in its config/project.json, else its project folder\'s name, each only when it follows the name rule); a name file the archive carries is replaced by the project\'s own. An archive that offers no usable name, imported without one, is refused with 400 validation.missing_field and nothing is created. Compatible with exports from exportProject. A component in a repeat is checked using the definitions in the archive. A refused placement prevents the import. A language\'s words are held to what setTranslationKeys takes: one that is neither a text nor a number is not brought in, and words_left_out names each by its language, its key and its type. The field is there only when one was left out.',
        'error_responses' => [
            '413.request.body_too_large' => 'The archive exceeded the server\'s post_max_size, so PHP discarded the request before the command ran. The response carries the real limit.',
            '413.validation.size_limit_exceeded' => 'Archive exceeds an entry-count, size or compression-ratio limit',
            '400.upload.failed' => 'File upload failed',
            '400.validation.invalid_zip' => 'Invalid or corrupted ZIP',
            '400.validation.invalid_structure' => 'ZIP missing required project files',
            '400.validation.unsafe_param' => 'An entry in the archive failed a check that refuses the whole archive, so nothing is created. errors[0].file names the entry and errors[0].reason the check: unsafe_path (the name is not a clean relative path), invalid_name (a page or a component whose file names it as no command could, or a route of routes.json that none could have, or two that lead to one page file: a route named as its parent with no page of its own, __name beside :name, two that differ by case alone; or a snippet whose category is none of QuickSite\'s, whose id is not its file\'s name or is another\'s; or an alias with an invalid stored address, target or type, or the address of a page: errors[0].value names it; rename or delete it in the project the archive comes from, then export that project again), invalid_type (a snippet\'s id, name or description that is no text, or its structure or translations that is no object: errors[0].value names it), missing_file (the project folder has no config.json, or no routes.json while it holds a page that needs an address), invalid_json (cannot be read, does not parse, or is not a JSON array or object), disallowed_content (the import policy or the content check refused it), invalid_setting (no LANGUAGES_SUPPORTED in config.json, a setting the command that writes it would refuse, or a language this installation\'s list does not hold — errors[0].value names the setting), invalid_storage_item (an item of data/storage.json that addStorageItem would refuse: a key with whitespace or named __proto__, a cookie whose name holds ;, , or = or starts with qs_ or qsp_, an unknown scope or category — errors[0].value names the key), invalid_resolver_delivery (delivery is invalid or set on a sign-in resolver in data/route-resolvers.json — errors[0].value names the route and resolver), invalid_social_value (a value of data/social-preview.json that setSocialPreview would refuse, or a part, a field or a page name it never writes — errors[0].value names it), unsafe_value (an unsafe attribute — errors[0].node and errors[0].attribute name it), invalid_type (a node, or a part of one, of another kind than a page reads), blocked_tag or invalid_component_reference (errors[0].value names the tag or reference).',
            '400.validation.incomplete_project' => 'Imported project is incomplete.',
            '400.validation.invalid_format' => 'The name holds a control character.',
            '400.validation.invalid_length' => 'The name has more than 60 characters once trimmed.',
            '400.validation.unencodable' => 'The name is not valid UTF-8 text.',
            '400.validation.invalid_type' => 'File must be a ZIP archive, or the name is not a string.',
            '400.validation.missing_field' => 'No archive was uploaded (send the ZIP as multipart/form-data), or no name was sent and the archive offers none that follows the rule.',
            '403.auth.forbidden' => 'The caller is not granted projects.create: as shipped, everyone signed in is.',
            '429.quota.rate_limited' => 'Too many uploads in the current period (upload_rate), or a window of the write rate is used up (see limits.write_rate in the overview). Both carry retry_after (seconds) and a message stating the limit in force; the write rate also names its window and sends Retry-After.',
            '500.server.directory_create_failed' => 'Failed to create project directory.',
            '500.server.extract_failed' => 'Failed to extract project files.',
            '500.server.file_write_failed' => 'Failed to write the project name, or to initialise imported project membership.',
            '500.server.missing_extension' => 'PHP lacks an extension on this server, which data names: ZIP, without which no archive is read, or DOM, which cleans a drawing (.svg), when the archive holds one. No project was made.',
            '500.server.rebuild_failed' => 'Failed to rebuild PHP files from JSON.',
            '507.quota.storage_exceeded' => 'Importing this archive would take the owner over their configured storage quota. Charged to the project owner, so the refusal is generic when the caller is not that owner.'
        ]
    ],
    
    'downloadExport' => [
        'description' => 'Downloads a previously exported project ZIP file',
        'method' => $__help_methods['downloadExport'],
        'parameters' => [
            'file' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Export filename to download',
                'example' => 'h4w8tn3ra_export_20250120_143022.zip'
            ],
            'project' => ['required' => false, 'type' => 'string', 'description' => 'Optional echo of the project in the URL marker. See project.mismatch.']
        ],
        'example_get' => 'GET /management/p/<projectId>/downloadExport?file=<projectId>_export_20250120_143022.zip [HTTP 200 application/zip]',
        'success_response' => [
            'status' => 200,
            'code' => 'binary',
            'message' => 'Streams application/zip as an attachment. NOT a JSON envelope.',
            'data' => null
        ],
        'error_responses' => [
            '400.validation.missing_field' => 'Missing file parameter',
            '400.validation.invalid_filename' => 'Invalid filename: a path separator, two dots together, or anything but letters, digits, dots, hyphens and underscores',
            '403.auth.forbidden' => 'The archive holds real keys of the project, and the caller may not set each kind it holds (setOAuthCredentials, setApiKey); data names the command, the file and the kinds that are not theirs (data.kinds)',
            '404.resource.not_found' => 'Export file not found',
            '409.export.not_ready' => 'The name is claimed by an export still being saved (the file is empty until the archive is moved over it); try again in a moment',
            '500.server.file_read_failed' => 'The archive is there and the server could not read it',
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.',
            '400.validation.invalid_type' => 'Only ZIP files can be downloaded.'
        ],
        'notes' => 'A saved archive stays until five newer ones of its project push it out (exportProject keeps the last 5) or clearExports removes it; one saved in the same second as another is named with _2, _3 and so on (exportProject), which this command takes like any other name. This command only serves archives that exportProject was asked to SAVE (save=true), once each is whole: a name exportProject has claimed and not yet filled answers 409 export.not_ready. An archive saved with the project\'s keys (exportProject, include_secrets) goes only to someone who may set each kind it holds: its files of keys are read in the archive itself, one with no key in it counting for nothing, and an archive that cannot be opened is taken as holding every kind. For an immediate download call exportProject with no options - streaming is its default and stores nothing, even when the client cuts the stream. A browser cannot fetch this with a plain link: the surface requires an Authorization header as well as the session cookie, so the archive has to be fetched with the header and handed to the user as a blob (the admin panel does this through QuickSiteAdmin.downloadFile).'
    ],
    
    // =========================================================================
    // BACKUP COMMANDS
    // =========================================================================
    
    'backupProject' => [
        'description' => 'Creates a timestamped backup of a project (internal backup, not for sharing)',
        'method' => $__help_methods['backupProject'],
        'parameters' => [
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Echo-check only. The project backed up is ALWAYS the one in the URL marker (/management/p/<projectId>/backupProject); this parameter cannot select a different one. Supply it and it must match the marker, or the call is refused with 400 project.mismatch.',
                'example' => 'h4w8tn3ra'
            ],
            'max_backups' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'Maximum backups to keep (default: 5, 0 = unlimited)',
                'validation' => 'A whole number from 0, or its digits',
                'example' => 5
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/backupProject [HTTP 200 backup.created]',
        'example_post_with_params' => 'POST /management/p/<projectId>/backupProject with body: {"max_backups": 3} [HTTP 200 backup.created]',
        'success_response' => [
            'status' => 200,
            'code' => 'backup.created',
            'message' => 'Backup created successfully: 2026-01-03_14-30-00',
            'data' => [
                'project' => 'h4w8tn3ra',
                'backup' => [
                    'name' => '2026-01-03_14-30-00',
                    'path' => 'backups/2026-01-03_14-30-00',
                    'size' => 1234567,
                    'size_formatted' => '1.18 MB',
                    'files' => 42,
                    'items' => ['config.php', 'routes.php', 'config', 'templates', 'translate', 'data', 'snippets', 'public'],
                    'created' => '2026-01-03_14-30-00'
                ],
                'total_backups' => 3,
                'max_backups' => 5,
                'deleted_old_backups' => [],
                'prune_failed' => [],
                'errors' => []
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/backupProject',
            '400.project.mismatch' => 'A name in the request disagreed with the project in the URL',
            '404.project.not_found' => 'Project not found',
            '400.validation.invalid_format' => 'Invalid project name.',
            '400.validation.invalid_type' => 'max_backups is not a whole number from 0. Nothing is backed up and no older backup is deleted.',
            '500.backup.create_failed' => 'The backup\'s folder could not be made, or the backup was copied and could not be put in the list, most often because another program holds one of its files open. Nothing is kept and no older backup is removed: back it up again.',
            '500.backup.folder_create_failed' => 'Failed to create backups directory.',
            '500.backup.no_files_copied' => 'No item could be copied. Nothing was kept and no older backup was deleted; the project is untouched (data.project_intact). data.errors says why.',
            '500.backup.incomplete' => 'An item could not be copied completely: data.failed_items names it, data.errors the paths, relative to the project. Nothing was kept - the incomplete copy is removed (data.backup_kept is false; data.leftover names it in the rare case it could not be: it is in no list of backups, and the next one removes it) - and no older backup was deleted. The project is untouched (data.project_intact); fix the cause and back it up again.',
            '507.quota.storage_exceeded' => 'A storage quota is configured and this backup would put the project owner over it: what the backup copies, less the older backups max_backups deletes for it. Nothing was written. Delete an older backup first.'
        ],
        'notes' => 'A backup holds what an export carries: config.php, routes.php, config/ (never the project\'s name, config/project.json), templates/, translate/, data/, snippets/ and public/ - never builds, exports or other backups, and nothing of who belongs to the project. Backups are stored in the project\'s backups/ folder. Once a backup is made whole, the oldest backups past max_backups are deleted; one that cannot be fully deleted does not fail the backup (the message and data.prune_failed name it). Nor does one left whole because this command had to wait for another change to the project, a restore that may need it: it is named the same way, and the next backup deletes it. A backup that cannot be made completely is not kept and deletes nothing older (500 backup.incomplete): restoring a partial copy would replace whole items of the project with it. With a storage quota configured, the backup is checked before anything is written, against the project OWNER\'s quota, and refused (507) when what it copies less what it deletes would not fit; while it is written, before the older backups go, the total can exceed the ceiling by the backups it then deletes. A link inside the project is not followed: what it points to is not copied into the backup. For sharing projects externally, use exportProject instead (JSON-only, secure).'
    ],
    
    'listBackups' => [
        'description' => 'Lists all available backups for a project',
        'method' => $__help_methods['listBackups'],
        'parameters' => [
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Echo-check only. The project listed is ALWAYS the one in the URL marker (/management/p/<projectId>/listBackups); this parameter cannot select a different one. Supply it and it must match the marker, or the call is refused with 400 project.mismatch.',
                'example' => 'h4w8tn3ra'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/listBackups [HTTP 200 backup.list_success]',
        'success_response' => [
            'status' => 200,
            'code' => 'backup.list_success',
            'message' => 'Found 3 backup(s)',
            'data' => [
                'project' => 'h4w8tn3ra',
                'backups' => [
                    [
                        'name' => '2026-01-03_14-30-00',
                        'type' => 'manual',
                        'size' => 1234567,
                        'size_formatted' => '1.18 MB',
                        'files' => 42,
                        'contents' => ['config.php', 'routes.php', 'config', 'templates', 'translate', 'data', 'snippets', 'public'],
                        'created' => 1704291000,
                        'created_formatted' => '2026-01-03 14:30:00',
                        'created_relative' => '2 hours ago'
                    ]
                ],
                'count' => 3,
                'total_size' => 3703701,
                'total_size_formatted' => '3.53 MB'
            ],
            'note' => '200 backup.list_empty: No backups folder exists yet.'
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/listBackups',
            '400.project.mismatch' => 'A name in the request disagreed with the project in the URL',
            '404.project.not_found' => 'Project not found',
            '400.validation.invalid_format' => 'Invalid project name.'
        ],
        'notes' => 'Backup types, read from the folder name: "pre-restore" (the snapshot restoreBackup takes when create_backup is asked) and "manual" (every other, backupProject\'s). contents lists the items the backup holds (see backupProject).'
    ],
    
    'restoreBackup' => [
        'description' => 'Restores a project from a backup, overwriting its current state. The pre-restore snapshot is OPT-IN (create_backup) and is NOT taken by default.',
        'method' => $__help_methods['restoreBackup'],
        'destructive' => true,
        'parameters' => [
            'backup' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Backup name (timestamp folder name)',
                'example' => '2026-01-03_14-30-00'
            ],
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Echo-check only. The project restored is ALWAYS the one in the URL marker (/management/p/<projectId>/restoreBackup); this parameter cannot select a different one. Supply it and it must match the marker, or the call is refused with 400 project.mismatch.',
                'example' => 'h4w8tn3ra'
            ],
            'create_backup' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Take a pre-restore snapshot before overwriting. The snapshot captures the project\'s CURRENT state - everything a backup holds (see backupProject) - into a new backup named pre-restore_<timestamp>, so the restore can be undone by restoring that snapshot. A snapshot that cannot be made completely stops the restore before anything is overwritten (500 backup.prerestore_failed). Default: false - no snapshot is taken and the current state is lost.',
                'example' => true
            ],
            'delete_backup' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Delete the restored backup once the restore is made, freeing the space it takes (data.backup_deleted). A restore that is not made keeps it. The storage quota counts the space it frees. Default: false.',
                'example' => false
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/restoreBackup with body: {"backup": "2026-01-03_14-30-00", "create_backup": true} [HTTP 200 restore.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'restore.success',
            'message' => 'Backup restored successfully: 2026-01-03_14-30-00',
            'data' => [
                'project' => 'h4w8tn3ra',
                'restored_backup' => '2026-01-03_14-30-00',
                'pre_restore_backup' => 'pre-restore_2026-01-03_16-45-22',
                'restored_items' => ['config.php', 'routes.php', 'config', 'templates', 'translate', 'data', 'snippets', 'public'],
                'pre_restore_items' => ['config.php', 'routes.php', 'config', 'templates', 'translate', 'data', 'snippets', 'public'],
                'backup_deleted' => false,
                'errors' => []
            ]
        ],
        'error_responses' => [
            '400.backup.name_required' => 'Backup name required',
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/restoreBackup',
            '400.project.mismatch' => 'The name in the body does not match the project in the URL marker',
            '400.validation.invalid_format' => 'Backup name or project name is not a valid identifier',
            '404.project.not_found' => 'Project not found',
            '404.backup.not_found' => 'Backup not found',
            '500.backup.prerestore_failed' => 'create_backup=true was requested but the pre-restore snapshot could not be made completely, or its folder could not be created: data.failed_items names what could not be copied. Nothing was overwritten and the incomplete snapshot was removed',
            '507.quota.storage_exceeded' => 'A storage quota is configured and the restore would put the project owner over it: what it brings back and the snapshot, less what they replace and, with delete_backup, the backup itself. Nothing was touched. Free space, or restore with delete_backup=true',
            '409.project.being_changed' => 'The restore was refused before it began, or a page or a command was still reading the project when its files were ready (data.busy_with is read, data.pre_restore_backup names the snapshot if one was taken): nothing was restored. Send it again after data.retry_after seconds (data.same_moment of this reference)',
            '500.restore.no_files_restored' => 'Nothing was restored, and the project is as it was (data.project_intact): an item could not be copied from the backup, or not be put in its place, as one that holds a folder mounted from another disk. data.failed_items names the items, data.errors the paths, data.pre_restore_backup the snapshot if one was taken. The backup is untouched (data.backup_intact) and can be restored again once the cause is fixed',
            '503.project.restore_unfinished' => 'The restore stopped while its files were taking their place, and the former ones can not all be put back yet, another program holding one of them. Nothing is lost: it is tried again at each request, and until then every request of the project is answered this',
            '507.restore.no_room' => 'The disk has no room for the files to restore beside the current ones, or for the snapshot: data.needed says how many bytes it takes. Nothing was touched',
            '400.validation.unsafe_param' => 'A structure file of the backup holds an attribute the write gate refuses (see editStructure). errors[0] names the file, the node and the attribute. Nothing is touched.'
        ],
        'notes' => 'DESTRUCTIVE: every item the chosen backup holds (config.php, routes.php, config/, templates/, translate/, data/, snippets/, public/) is overwritten from it; an item it does not hold is left as it is, and config/project.json is never touched, so the project keeps the name it has. Nor does a restore change who may use the project: no backup says. There is NO automatic safety net- pass create_backup=true to snapshot the current state first (data.pre_restore_backup then names it, and restoring that snapshot undoes this restore). Omit it and data.pre_restore_backup is null and the state being overwritten is not recoverable from within QuickSite. The admin panel asks before it restores and sends create_backup according to the answer; a direct API caller gets no such prompt. A restore is made whole or not at all: the files are copied beside the current ones first, and nothing of the project changes if one of them cannot be; then they take their place all at once, within milliseconds, and a page or a command that reads meanwhile is given the former project or the restored one, never files of both. A restore that stops anywhere, its process killed included, leaves the former project or the restored one. The backup is only read, never changed, so it can be restored again. A change to the project sent meanwhile waits, then applies to the restored project; one that waited ten seconds is refused (data.same_moment of this reference). The former items are removed after, using the same removal rules as deleteProject. A link inside the backup is not followed either: what it points to is not restored. With delete_backup=true the backup is deleted once the restore is made (data.backup_deleted); one that is not made keeps it. With a storage quota configured, the restore is checked before anything is touched, against the project OWNER\'s quota (507 when it would not fit).'
    ],

    'deleteBackup' => [
        'description' => 'Deletes a specific backup',
        'method' => $__help_methods['deleteBackup'],
        'parameters' => [
            'backup' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Backup name to delete',
                'example' => '2026-01-03_14-30-00'
            ],
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Echo-check only. The project deleted from is ALWAYS the one in the URL marker (/management/p/<projectId>/deleteBackup); this parameter cannot select a different one. Supply it and it must match the marker, or the call is refused with 400 project.mismatch.',
                'example' => 'h4w8tn3ra'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteBackup?backup=2026-01-03_14-30-00 [HTTP 200 backup.deleted]',
        'success_response' => [
            'status' => 200,
            'code' => 'backup.deleted',
            'message' => 'Backup deleted successfully: 2026-01-03_14-30-00',
            'data' => [
                'project' => 'h4w8tn3ra',
                'deleted_backup' => '2026-01-03_14-30-00',
                'freed_space' => 1234567,
                'freed_space_formatted' => '1.18 MB',
                'remaining_backups' => 2
            ]
        ],
        'error_responses' => [
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/deleteBackup',
            '400.backup.name_required' => 'Backup name is required.',
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.validation.invalid_format' => 'Invalid backup name. Invalid project name.',
            '404.backup.not_found' => 'No backup with that id exists for this project.',
            '404.project.not_found' => 'The project in the URL marker has no backup directory.',
            '500.backup.delete_failed' => 'Failed to delete backup directory.'
        ]
    ],
    
    'clearExports' => [
        'description' => 'Clears the exported project ZIP files belonging to the targeted project. Useful to free up disk space after exports have been downloaded.',
        'method' => $__help_methods['clearExports'],
        'parameters' => [
            'confirm' => [
                'required' => true,
                'type' => 'boolean',
                'description' => 'Safety confirmation. Without confirm=true the command refuses and deletes nothing.',
                'example' => true
            ],
            'project' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Redundant echo of the URL marker. It cannot select another project: a value that disagrees with the marker is refused. Present only as a filter on the filename prefix within the marker project\'s own exports folder.',
                'example' => 'h4w8tn3ra'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/clearExports with body: {"confirm": true} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => '5 export file(s) deleted',
            'data' => [
                'deleted_count' => 5,
                'deleted_files' => ['h4w8tn3ra_export_20260807_101500.zip'],
                'failed_count' => 0,
                'failed_files' => [],
                'freed_space' => '15.5 MB'
            ],
            'note' => '207 operation.partial_success: Some archives were deleted and some could not be removed. data.failed_files names the survivors and errors lists them; the deletions that DID happen are real.'
        ],
        'error_responses' => [
            '400.validation.confirmation_required' => 'confirm was not true; nothing was deleted',
            '400.validation.invalid_format' => 'The project filter is not a valid project name',
            '500.server.delete_failed' => 'Every archive that was found failed to delete (deleted_count is 0)',
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.'
        ],
        'notes' => 'Project-scoped: deletes .zip files only in the targeted project\'s own exports folder (<secure>/projects/<id>/exports/). It cannot reach another project\'s archives. Does not affect project data or backups. A run in which any unlink fails NEVER answers 200 — check the status/code, not just data.deleted_count.'
    ],

    // JAVASCRIPT FUNCTIONS / INTERACTIONS
    // ==========================================
    
    'listJsFunctions' => [
        'description' => 'Lists all available QS.* JavaScript functions that can be used in {{call:...}} syntax for page interactions. Returns core built-in functions from qs.js.',
        'method' => $__help_methods['listJsFunctions'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/listJsFunctions [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'JavaScript functions retrieved successfully',
            'data' => [
                'functions' => [
                    [
                        'name' => 'show',
                        'category' => 'dom-toggle',
                        'signature' => 'QS.show(target, hideClass?)',
                        'args' => [
                            [
                                'name' => 'target',
                                'type' => 'string',
                                'required' => true,
                                'description' => 'CSS selector for element(s) to show',
                                'inputType' => 'selector'
                            ],
                            [
                                'name' => 'hideClass',
                                'type' => 'string',
                                'required' => false,
                                'default' => 'hidden',
                                'description' => 'Class to remove',
                                'inputType' => 'class'
                            ]
                        ],
                        'description' => 'Show element(s) by removing the hidden class',
                        'example' => '{{call:show:#modal}}',
                        'events' => ['onclick', 'ondblclick'],
                        'type' => 'core'
                    ]
                ],
                'count' => 27,
                'core_count' => 27,
                'custom_count' => 0,
                'names' => ['show', 'hide'],
                'core_names' => ['show', 'hide'],
                'custom_names' => [],
                'syntax' => '{{call:functionName:arg1,arg2,...}}',
                'special_keywords' => ['event', 'this'],
                'library_paths' => [
                    'core' => '/scripts/qs.js'
                ]
            ]
        ],
        'error_responses' => [
        ],
        'notes' => 'Returns the functions built into the QS namespace, each with its category, signature, arguments, events and an example, from the QS verb catalogue; a function that makes a request also carries sends: true. custom_count is always 0: a site adds no function of its own. Use {{call:functionName:arg1,arg2}} syntax in structure params like onclick, oninput. On a submit, the page stays when the chain holds a function marked sends, or when the form has no action of its own: the page writes QS.prevent(event) at the head of the chain. A form with its own action whose chain sends nothing still posts there once the chain has run. validate stops a submit only when the form is invalid, or cannot be found. prevent keeps a link from leaving: {{call:prevent:event}}. A GET or HEAD fetch whose body holds a password field is not sent.'
    ],

    'listDataBindings' => [
        'description' => 'Lists the QuickSite-runtime `data-*` attribute catalog — what each attribute does, what value shape it expects, which attrs it pairs with. Consumed by the in-editor autocomplete in the Add Element wizard so users can discover which data-* attributes the runtime recognises (data-state-*, data-auth-*, data-storage-*, data-consent-*, data-bind, data-error-for, data-qs-complex, …). Single source of truth lives in <secure>/src/functions/qsDataAttributeCatalog.php.',
        'method' => $__help_methods['listDataBindings'],
        'path_parameters' => ['all' => 'segments'],
        'parameters' => [],
        'url_segments' => [
            'all' => '(optional) Pass /all as the first URL segment to include editor-chrome entries (`internal: true`) like data-qs-textkey, data-qs-node, data-qs-struct — normally hidden from the user-facing picker.'
        ],
        'example_get' => 'GET /management/p/<projectId>/listDataBindings [HTTP 200 operation.success]',
        'example_get_all' => 'GET /management/p/<projectId>/listDataBindings/all [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'N data-* attribute(s) in the catalog',
            'data' => [
                'entries' => [
                    [
                        'name' => 'data-state-show',
                        'description' => 'Toggle the standard `hidden` attribute on truthiness of a state-store field…',
                        'category' => 'state',
                        'valueShape' => 'store-field-ref',
                        'valuePlaceholder' => 'storeId.fieldName',
                        'tagsAllowed' => ['*'],
                        'docAnchor' => 'ADMIN_PANEL.md#96-state-stores',
                        'examplePayload' => '<button data-state-show="people.nextPage">Next</button>',
                        'since' => 'v1.0.0-beta.7'
                    ]
                ],
                'by_category' => '{state: [...], auth: [...], storage: [...], consent: [...], template: [...], form: [...], complex: [...]}',
                'count' => 23,
                'include_internal' => false,
                'names' => ['data-state-value', 'data-state-list', '…'],
                'categories' => ['state', 'auth', 'storage', 'consent', 'template', 'form', 'complex'],
            ]
        ],
        'error_responses' => [],
        'notes' => 'Returns the user-facing data-* entries by default (state / auth / storage / consent / template / form / complex categories). Pass /all to also include the editor-chrome entries (data-qs-textkey, -raw, -textonly, -node, -struct and the like). Each entry carries `valueShape` to drive smart widget UI, optional `companion` for paired attrs (e.g. data-auth-show ↔ data-auth-source), and `docAnchor` linking to the deep-dive section in ADMIN_PANEL.md or ARCHITECTURE.md.'
    ],
    
    // ==========================================
    // INTERACTION MANAGEMENT COMMANDS
    // ==========================================
    
    'listInteractions' => [
        'description' => 'Lists all interactions ({{call:...}} bindings) on a specific element. Returns parsed interactions grouped by event, available events for the element type, and element info.',
        'method' => $__help_methods['listInteractions'],
        'path_parameters' => ['structType' => 'segments', 'pageName' => 'segments', 'nodeId' => 'segments'],
        'parameters' => [
            'structType' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: page, menu, footer, or component',
                'example' => 'page'
            ],
            'pageName' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Page name, or component name (required when structType is "page" or "component")',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID: the dot-path from data-qs-node (getStructure with showIds lists them)',
                'example' => '0.1'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/listInteractions/page/home/0.1 [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Interactions retrieved successfully',
            'data' => [
                'interactions' => [
                    [
                        'event' => 'onclick',
                        'function' => 'toggleHide',
                        'params' => ['#menu'],
                        'raw' => '{{call:toggleHide:#menu}}'
                    ],
                    [
                        'event' => 'onmouseenter',
                        'function' => 'addClass',
                        'params' => ['.tooltip', 'visible'],
                        'raw' => '{{call:addClass:.tooltip,visible}}'
                    ]
                ],
                'groupedByEvent' => [
                    'onclick' => [
                        [
                            'function' => 'toggleHide',
                            'params' => ['#menu'],
                            'raw' => '{{call:toggleHide:#menu}}'
                        ]
                    ]
                ],
                'availableEvents' => ['onclick', 'ondblclick', 'onmouseenter', 'onmouseleave', 'onfocus', 'onblur'],
                'availableEventsGrouped' => '(the same events, grouped: common, less common, advanced)',
                'element' => [
                    'tag' => 'button',
                    'nodeId' => '0.1',
                    'class' => null,
                    'id' => 'menu-toggle'
                ],
                'totalInteractions' => 2
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'structType and nodeId are required',
            '404.node.not_found' => 'Node not found in structure',
            '400.validation.invalid_value' => 'The structType parameter is not one of menu, footer, page, component.',
            '404.file.not_found' => 'The structure file for the requested page (or for the menu, footer or component) does not exist.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.internal_error' => 'Invalid JSON in structure file.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form).',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '400.validation.invalid_format' => 'A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).'
        ],
        'notes' => 'Available events are filtered by element tag type. Forms get onsubmit/onreset, inputs get oninput/onchange, media elements get onplay/onpause/onended. Interactions are parsed from {{call:...}} syntax in event params.'
    ],
    
    'addInteraction' => [
        'description' => 'Adds an interaction ({{call:...}}) to an element\'s event attribute. Generates the call syntax automatically from function name and params.',
        'method' => $__help_methods['addInteraction'],
        'parameters' => [
            'structType' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: page, menu, footer, or component',
                'example' => 'page'
            ],
            'pageName' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Page name, or component name (required when structType is "page" or "component")',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID: the dot-path from data-qs-node (getStructure with showIds lists them)',
                'example' => '0.1'
            ],
            'event' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Event name (onclick, onmouseenter, oninput, etc.)',
                'example' => 'onclick'
            ],
            'function' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Function name from listJsFunctions (core or custom)',
                'example' => 'toggleHide'
            ],
            'params' => [
                'required' => false,
                'type' => 'array',
                'description' => 'Function parameters as array of strings',
                'example' => '["#contact-modal"]'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/addInteraction with body: {"structType": "page", "pageName": "home", "nodeId": "0.1", "event": "onclick", "function": "show", "params": ["#contact-modal"]} [HTTP 201 operation.success]',
        'success_response' => [
            'status' => 201,
            'code' => 'operation.success',
            'message' => 'Interaction added successfully',
            'data' => [
                'event' => 'onclick',
                'interaction' => [
                    'function' => 'show',
                    'params' => ['#contact-modal'],
                    'raw' => '{{call:show:#contact-modal}}'
                ],
                'fullEventValue' => '{{call:toggleHide:#menu}} {{call:show:#contact-modal}}',
                'nodeId' => '0.1'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'structType, nodeId, event, and function are required; or one of the verb\'s arguments failed validation, in which case errors[] carries a field, an index and a reason per argument.',
            '404.node.not_found' => 'Node not found in structure',
            '400.validation.invalid_format' => 'Invalid function name format. A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '400.validation.invalid_value' => 'The structType parameter is not one of menu, footer, page, component; or event is not a valid HTML event attribute (UNIVERSAL_EVENTS plus the entry for the node tag in TAG_SPECIFIC_EVENTS).',
            '404.file.not_found' => 'The structure file for the requested page (or for the menu, footer or component) does not exist.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '422.node.invalid_target' => 'Interactions must be attached to a tag node, not a text node. Select the parent element (e.g. the button or link) and try again.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to save structure file.',
            '500.server.internal_error' => 'Invalid JSON in structure file. Failed to update node.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). structType, nodeId, event or function that is neither a string nor a number; or an argument in params that is a list or an object (params[0]). errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '422.validation.unknown_verb' => 'function is a well-formed name but is not in the QS verb catalogue.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'If the event already has interactions, the new one is appended (space-separated). Use listJsFunctions to get available function names. Params array order must match function argument order.'
    ],
    
    'editInteraction' => [
        'description' => 'Edits an existing interaction on an element. Replaces the interaction at the specified index within the event.',
        'method' => $__help_methods['editInteraction'],
        'parameters' => [
            'structType' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: page, menu, footer, or component',
                'example' => 'page'
            ],
            'pageName' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Page name, or component name (required when structType is "page" or "component")',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID: the dot-path from data-qs-node (getStructure with showIds lists them)',
                'example' => '0.1'
            ],
            'event' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Event name containing the interaction to edit',
                'example' => 'onclick'
            ],
            'index' => [
                'required' => true,
                'type' => 'integer',
                'description' => 'Index of the interaction within the event (0-based)',
                'example' => 0
            ],
            'function' => [
                'required' => true,
                'type' => 'string',
                'description' => 'New function name',
                'example' => 'toggleHide'
            ],
            'params' => [
                'required' => false,
                'type' => 'array',
                'description' => 'New function parameters',
                'example' => '["#modal", "invisible"]'
            ],
            'newEvent' => [
                'required' => false,
                'type' => 'string',
                'description' => 'New event name to move this interaction to (optional, for changing the event)',
                'example' => 'oninput'
            ]
        ],
        'example_put' => 'PUT /management/p/<projectId>/editInteraction with body: {"structType": "page", "pageName": "home", "nodeId": "0.1", "event": "onclick", "index": 0, "function": "toggleHide", "params": ["#modal"]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Interaction updated successfully',
            'data' => [
                'event' => 'onclick',
                'index' => 0,
                'oldInteraction' => '{{call:toggleHide:#menu}}',
                'newInteraction' => [
                    'function' => 'toggleHide',
                    'params' => ['#modal'],
                    'raw' => '{{call:toggleHide:#modal}}'
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'structType, nodeId, event, index, and function are required; or one of the verb\'s arguments failed validation, in which case errors[] carries a field, an index and a reason per argument.',
            '404.node.not_found' => 'Node not found in structure',
            '404.interaction.not_found' => 'No interaction found at specified index',
            '400.validation.invalid_format' => 'Invalid function name format. A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '400.validation.invalid_value' => 'The structType parameter is not one of menu, footer, page, component; index is not a non-negative integer; or event / newEvent is not a valid HTML event attribute.',
            '404.file.not_found' => 'The structure file for the requested page (or for the menu, footer or component) does not exist.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '422.node.invalid_target' => 'Interactions must be attached to a tag node, not a text node. Select the parent element and try again.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to save structure file.',
            '500.server.internal_error' => 'Invalid JSON in structure file. Failed to update node.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). structType, nodeId, event, newEvent or function that is neither a string nor a number; index that is no whole number, null included; or an argument in params that is a list or an object (params[0]). errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '422.validation.unknown_verb' => 'function is a well-formed name but is not in the QS verb catalogue.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Index is 0-based within the specific event. Use listInteractions to find the correct index. Only replaces the interaction at that index, other interactions on the same event are preserved.'
    ],
    
    'deleteInteraction' => [
        'description' => 'Deletes an interaction from an element. Can delete a specific interaction by index or all interactions on an event.',
        'method' => $__help_methods['deleteInteraction'],
        'parameters' => [
            'structType' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Structure type: page, menu, footer, or component',
                'example' => 'page'
            ],
            'pageName' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Page name, or component name (required when structType is "page" or "component")',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'nodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Node ID: the dot-path from data-qs-node (getStructure with showIds lists them)',
                'example' => '0.1'
            ],
            'event' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Event name containing the interaction(s) to delete',
                'example' => 'onclick'
            ],
            'index' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'Index of specific interaction to delete (omit to delete all on event)',
                'example' => 0
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteInteraction with body: {"structType": "page", "pageName": "home", "nodeId": "0.1", "event": "onclick", "index": 0} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Interaction deleted successfully',
            'data' => [
                'event' => 'onclick',
                'deletedCount' => 1,
                'deletedInteractions' => ['{{call:toggleHide:#menu}}'],
                'remainingCount' => 0,
                'remainingValue' => null
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'structType, nodeId, and event are required',
            '404.node.not_found' => 'Node not found in structure',
            '404.interaction.not_found' => 'No interaction found on this event',
            '400.validation.invalid_value' => 'The structType parameter is not one of menu, footer, page, component; or event is not a valid HTML event attribute.',
            '404.file.not_found' => 'The structure file for the requested page (or for the menu, footer or component) does not exist.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '500.server.file_read_failed' => 'Failed to read structure file.',
            '500.server.file_write_failed' => 'Failed to save structure file.',
            '500.server.internal_error' => 'Invalid JSON in structure file. Failed to update node.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). structType, nodeId or event that is neither a string nor a number; or index that is no whole number, null included. errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '400.validation.invalid_format' => 'A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it).',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'If index is omitted, ALL interactions on that event are removed (the event param is deleted entirely). If index is provided, only that specific interaction is removed and others are preserved.'
    ],

    'getPageEvents' => [
        'description' => 'Returns the page-level event interactions attached to one page — the document-level onload / onresize / onscroll handlers, as opposed to the element-level events listInteractions reports.',
        'method' => $__help_methods['getPageEvents'],
        'url_structure' => '/management/p/<projectId>/getPageEvents/{pageName}',
        'parameters' => [
            '{pageName}' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page/route name, as URL segments. A nested route is written with slashes, exactly as the route reads — the segments after the command name are joined back together.',
                'example' => 'docs/commands',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares).'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getPageEvents/home [HTTP 200 operation.success] or GET /management/p/<projectId>/getPageEvents/docs/commands [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Page events retrieved',
            'data' => [
                'pageName' => 'home',
                'events' => [
                    'onload' => ['{{call:fetchState:commandsList}}', '{{call:toast:Hi,info}}']
                ],
                'interactions' => [
                    [
                        'event' => 'onload',
                        'index' => 0,
                        'function' => 'fetchState',
                        'params' => ['commandsList'],
                        'raw' => '{{call:fetchState:commandsList}}'
                    ]
                ],
                'availableEvents' => ['onload', 'onresize', 'onscroll'],
                'count' => 1
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'No page name was given — the URL carried no segment after the command.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '400.validation.invalid_format' => 'A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule.'
        ],
        'notes' => 'data.events is the raw stored map of event name to call strings; data.interactions is the same content parsed into function + params, with the index each call sits at — that index is what addPageEvent returns and what editPageEvent and deletePageEvent take. A page with nothing attached answers 200 with an empty events map and count 0, so absence is not an error. data.availableEvents is the fixed set of page-level events; element-level events live on nodes and are reached through listInteractions.'
    ],

    'addPageEvent' => [
        'description' => 'Appends a page-level event interaction — a QS.* call fired on the document\'s onload, onresize or onscroll for one page. The element-level counterpart is addInteraction.',
        'method' => $__help_methods['addPageEvent'],
        'url_structure' => '/management/p/<projectId>/addPageEvent',
        'parameters' => [
            'pageName' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page/route the event belongs to. Nested routes are written with slashes.',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares).'
            ],
            'event' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page-level event to attach to.',
                'example' => 'onload',
                'validation' => 'Exactly one of onload, onresize, onscroll.'
            ],
            'function' => [
                'required' => true,
                'type' => 'string',
                'description' => 'QS.* verb to call. Must be a name in the QS verb catalogue.',
                'example' => 'onScrollFetchState',
                'validation' => 'Must match an identifier — a letter or underscore followed by letters, digits or underscores — and name a catalogued verb.'
            ],
            'params' => [
                'required' => false,
                'type' => 'array',
                'description' => 'Positional arguments for the verb. A single non-array value is wrapped into a one-element array. Each argument is checked against the verb\'s catalogue signature: a required argument may not be empty, and an argument the catalogue types as a route parameter must name a :param of the page\'s own route.',
                'example' => '["scrollingStore", "200", "100"]'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/addPageEvent with body: {"pageName": "home", "event": "onload", "function": "onScrollFetchState", "params": ["scrollingStore", "200", "100"]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Page event added successfully',
            'data' => [
                'pageName' => 'home',
                'event' => 'onload',
                'callSyntax' => '{{call:onScrollFetchState:scrollingStore,200,100}}',
                'index' => 0
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'pageName, event or function is missing or empty; or one of the verb\'s arguments failed validation, in which case errors[] carries a field, an index and a reason per argument.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '400.validation.invalid_value' => 'event is not one of onload, onresize, onscroll.',
            '400.validation.invalid_format' => 'function is not a valid identifier. A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '422.validation.unknown_verb' => 'function is a well-formed name but is not in the QS verb catalogue.',
            '500.server.file_write_failed' => 'The page-events file could not be written.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). event or function that is neither a string nor a number; or an argument in params that is a list or an object (params[0]). errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'The call is appended to the event\'s list, and data.index is the position it landed at — pass that index to editPageEvent or deletePageEvent. The verb\'s arguments are validated against the catalogue, but the catalogue\'s own events list is NOT enforced here: a verb documented only for click events is accepted on onload. Prefer onScrollFetchState over a raw onscroll fetchState for infinite scroll — it carries the debounce and exhausted guards. Adding the first event for a page creates the project\'s page-events file and its data folder if they do not exist yet.'
    ],

    'editPageEvent' => [
        'description' => 'Edits an existing page-level event interaction (onload/onresize/onscroll). Replaces the call at the given index, optionally moving it to a different page-level event.',
        'method' => $__help_methods['editPageEvent'],
        'parameters' => [
            'pageName' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page/route name as stored in data/page-events.json',
                'example' => 'test/scrolling',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares).'
            ],
            'event' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Current page-level event holding the interaction: onload, onresize, or onscroll',
                'example' => 'onload'
            ],
            'index' => [
                'required' => true,
                'type' => 'integer',
                'description' => '0-based index of the interaction within the event array',
                'example' => 0
            ],
            'function' => [
                'required' => true,
                'type' => 'string',
                'description' => 'New QS.* function name (a name in the QS verb catalogue)',
                'example' => 'onScrollFetchState'
            ],
            'params' => [
                'required' => false,
                'type' => 'array',
                'description' => 'New function parameters (positional)',
                'example' => '["scrollingStore", "200", "100"]'
            ],
            'newEvent' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Move the interaction to a different page-level event (onload/onresize/onscroll). Omit to keep on the current event.',
                'example' => 'onscroll'
            ]
        ],
        'example_put' => 'PUT /management/p/<projectId>/editPageEvent with body: {"pageName": "test/scrolling", "event": "onload", "index": 0, "function": "onScrollFetchState", "params": ["scrollingStore", "200", "100"]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Page event updated successfully',
            'data' => [
                'pageName' => 'test/scrolling',
                'event' => 'onload',
                'index' => 0,
                'oldCallSyntax' => '{{call:onScrollFetchState:scrollingStore,50,100}}',
                'newInteraction' => [
                    'function' => 'onScrollFetchState',
                    'params' => ['scrollingStore', '200', '100'],
                    'raw' => '{{call:onScrollFetchState:scrollingStore,200,100}}'
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'pageName, event, index, and function are required; or one of the verb\'s arguments failed validation, in which case errors[] carries a field, an index and a reason per argument.',
            '400.validation.invalid_value' => 'event/newEvent not in [onload, onresize, onscroll], or index negative',
            '400.validation.invalid_format' => 'function name does not match identifier pattern. A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '404.data.not_found' => 'page-events.json file is missing',
            '404.interaction.not_found' => 'No interaction at the given (event, index) for this page',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_read_failed' => 'Failed to read page events file.',
            '500.server.file_write_failed' => 'Failed to save page events file.',
            '500.server.internal_error' => 'Invalid JSON in page events file. Failed to encode page events JSON.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form). event, newEvent or function that is neither a string nor a number; index that is no whole number, null included; or an argument in params that is a list or an object (params[0]). errors[0].field names it.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '422.validation.unknown_verb' => 'function is a well-formed name but is not in the QS verb catalogue.'
        ],
        'notes' => 'When newEvent differs from event, the interaction is spliced out of the source event and pushed onto the new event (empty event/page entries are cleaned up). When newEvent is omitted or equal, the call is replaced in-place at the same index. Counterpart to editInteraction (which edits element-level events on a node).'
    ],

    'deletePageEvent' => [
        'description' => 'Removes one page-level event interaction, identified by its page, its event and its index within that event\'s list.',
        'method' => $__help_methods['deletePageEvent'],
        'url_structure' => '/management/p/<projectId>/deletePageEvent',
        'parameters' => [
            'pageName' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page/route holding the interaction, as stored in the project\'s page-events file. Nested routes are written with slashes.',
                'example' => 'home'
            ],
            'event' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page-level event the interaction sits on: onload, onresize or onscroll.',
                'example' => 'onload'
            ],
            'index' => [
                'required' => true,
                'type' => 'integer',
                'description' => '0-based position of the interaction within that event\'s list, as reported by getPageEvents.',
                'example' => 0,
                'validation' => 'Cast to an integer, so a numeric string is accepted. Must be at least 0 and less than the number of interactions on that event.'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deletePageEvent with body: {"pageName": "home", "event": "onload", "index": 0} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Page event deleted successfully',
            'data' => [
                'pageName' => 'home',
                'event' => 'onload',
                'index' => 0,
                'removed' => '{{call:fetchState:commandsList}}'
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'pageName, event or index is missing.',
            '404.data.not_found' => 'The project has no page-events file yet, or that page and event hold no interactions. An unknown page name reports this rather than a route error — this command reads the stored events, it does not check the route table.',
            '400.validation.invalid_value' => 'index is negative or beyond the last interaction on that event.',
            '400.validation.invalid_type' => 'pageName or event is neither a string nor a number, or index is no whole number, null included. errors[0].field names it.',
            '500.server.file_write_failed' => 'The page-events file could not be written.'
        ],
        'notes' => 'data.removed returns the call string that was deleted, so the caller can undo by passing it back through addPageEvent. Removing the last interaction on an event drops the event, and removing the last event on a page drops the page, so an emptied page does not linger in the file. Indexes shift after a delete: re-read getPageEvents before deleting a second interaction from the same event.'
    ],

    'importStructureTranslations' => [
        'description' => 'Bulk-write translation values for a complex-element subtree (currently: Table) by submitting a CSV-shaped grid in another language. Each value is written to the translation key of its corresponding cell. Cells without a single translation key are skipped. The target structure must exist on the named page and its header width and body row count must match the pasted grid.',
        'method' => $__help_methods['importStructureTranslations'],
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page route containing the target structure',
                'example' => 'test/complex-element',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares).'
            ],
            'kind' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Complex-element kind. Currently only "table" is supported.',
                'example' => 'table'
            ],
            'structureId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The data-qs-complex-id attribute value on the target structure (matches the table id stamped by the Table builder).',
                'example' => 'q1Sales'
            ],
            'language' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Target language',
                'example' => 'fr',
                'validation' => 'One of the project\'s languages (getLangList returns them)'
            ],
            'header' => [
                'required' => false,
                'type' => 'array',
                'description' => 'Header row cell values (one per column). Empty array [] when the table has no <thead>.',
                'example' => '["Trimestre", "Ventes", "Notes"]'
            ],
            'rows' => [
                'required' => true,
                'type' => 'array',
                'description' => 'Body rows — array of arrays of cell values. Width must match the existing table\'s column count.',
                'example' => '[["Q1", "100", "..."], ["Q2", "150", "..."]]'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/importStructureTranslations with body: {"route": "test/complex-element", "kind": "table", "structureId": "q1Sales", "language": "fr", "header": ["Trimestre","Ventes","Notes"], "rows": [["Q1","100","..."]]} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Translations imported for "q1Sales" (fr).',
            'data' => [
                'route' => 'test/complex-element',
                'kind' => 'table',
                'structureId' => 'q1Sales',
                'language' => 'fr',
                'keysWritten' => 6,
                'dimensions' => ['hasHead' => true, 'headerCols' => 3, 'bodyRows' => 1, 'cols' => 3]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'route, kind, structureId, language, and rows are required',
            '400.validation.invalid_value' => 'unsupported kind, language not in project config, or rows malformed',
            '400.validation.invalid_format' => 'structureId does not match HTML id format. A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule. Or a word it writes clashes with the shape of a words file (a word where a group of words must go, or a group where a word goes), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, errors[] and data.collisions name each clash, and nothing was written.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both, or the route has no page JSON file.',
            '404.structure.not_found' => 'no <table data-qs-complex-id=X> found on the page (table may predate the marker: re-create it with the Table wizard, then delete the old one)',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '422.validation.dimension_mismatch' => 'pasted grid dimensions do not match the existing table — response data carries the expected vs got diff',
            '422.validation.shared_key' => 'Cells that show the same translation key hold different words in the pasted grid. data.conflicts names each key and its cells (section header or body, row, column and value, counted from 1). Nothing was written.',
            '500.server.file_read_failed' => 'page JSON file unreadable',
            '500.server.file_write_failed' => 'translation file write failed',
            '500.server.internal_error' => 'The page JSON is malformed, a complex table node\'s dimensions could not be measured, or the merged translations could not be encoded. The offending element is named in the message.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '400.validation.invalid_type' => 'route, kind, structureId or language is neither a string nor a number (a list, a boolean): refused before it is read. Or a cell of header or rows that is a list, an object or a boolean (null writes an empty word). errors[0].field names it (rows[0][2]).',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Counterpart to the Table wizard\'s Translatable paste mode (which CREATES + writes the FIRST language\'s values). This command is for adding additional languages to an existing structure. The words go through the shared translation writer: an import in the default language is copied into default.json, which on a one-language site is the file its pages read, so the import shows there. Cells that show one key must hold the same word, a cell the grid leaves out counting as an empty one. Empty cells in the pasted grid become empty translation values (NOT skipped: every key of the grid is written). Until such a key has a word, the page shows {translation missing: <key>} in its place, as for a key nobody wrote.'
    ],

    // =========================================================================
    // STATE STORE COMMANDS
    // =========================================================================

    'getStateStores' => [
        'description' => 'Reads per-page state-store definitions. A state store is a named, endpoint-bound client view-model that gives interactions memory (pagination, search, filters, infinite scroll, auth state). Returns the store-set for a single route, or every route when "route" is omitted.',
        'method' => $__help_methods['getStateStores'],
        'parameters' => [
            'route' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Page/route name. Omit (or send empty) to retrieve stores for ALL routes. "pageName" is accepted as an alias.',
                'example' => 'home',
                'alias' => 'pageName'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getStateStores?route=home (single route) [HTTP 200 operation.success] or GET /management/p/<projectId>/getStateStores (all routes) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'State stores retrieved',
            'data' => [
                'route' => 'home',
                'stores' => [
                    'commandsList' => [
                        'endpoint' => '@help-api/list',
                        'fetchOnLoad' => true,
                        'fields' => [
                            'page' => [
                                'dir' => 'request',
                                'init' => 'query:page',
                                'default' => 1
                            ],
                            'items' => [
                                'dir' => 'response',
                                'from' => 'data',
                                'append' => false
                            ]
                        ]
                    ]
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_type' => 'route (or pageName) is neither a string nor a number. errors[0].field names it.'
        ],
        'notes' => 'Read-only. When "route" is provided the "stores" object holds only that route\'s stores ({storeId => def}); when omitted it is keyed by route ({route => {storeId => def}}). Definitions live in the per-project data/state-stores.json sidecar and are emitted to the client as window.QS_STATE_STORES for the qs.js runtime (QS.getState / QS.setState / QS.fetchState). With no route, data.route is null.'
    ],

    'setStateStores' => [
        'description' => 'Replaces a page\'s state-store definitions (read-modify-write: the admin panel sends the route\'s FULL store-set). An empty "stores" object clears the route\'s entry. Each store binds ONE endpoint and declares fields with a direction, an init source, and/or a response path.',
        'method' => $__help_methods['setStateStores'],
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Page/route name to write stores for. "pageName" is accepted as an alias.',
                'example' => 'home',
                'alias' => 'pageName',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares).'
            ],
            'stores' => [
                'required' => true,
                'type' => 'object',
                'description' => 'Map of {storeId => storeDefinition} that REPLACES the route\'s entire store-set. Send {} to clear the route. Store id must start with a letter, then letters/digits/underscore/hyphen.',
                'example' => '{"commandsList": {"endpoint": "@help-api/list", "fetchOnLoad": true, "fields": {"page": {"dir": "request", "init": "query:page", "default": 1}, "items": {"dir": "response", "from": "data", "append": false}}}}'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/setStateStores with body: {"route": "home", "stores": {"results": {"endpoint": "@search-api/query", "fields": {"q": {"dir": "request", "init": "query:q", "default": ""}, "items": {"dir": "response", "from": "data.results"}}}}} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'State stores saved',
            'data' => [
                'route' => 'home',
                'stores' => [
                    'results' => [
                        'endpoint' => '@search-api/query',
                        'fields' => [
                            'q' => ['dir' => 'request', 'init' => 'query:q', 'default' => ''],
                            'items' => ['dir' => 'response', 'from' => 'data.results']
                        ]
                    ]
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'Missing/invalid "route", or "stores" is not an object',
            '400.validation.invalid_value' => 'A store failed validation (bad store id; endpoint not "@apiId/endpointId"; no fields; bad field name; dir not request|response|both; or missing "from" for a response/both field)',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '400.validation.invalid_type' => 'A page name that is neither a string nor a number (a number is read as its string form).',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '400.validation.invalid_format' => 'A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Store definition shape — endpoint: "@apiId/endpointId" (required); fetchOnLoad: bool (optional); fields: {name => {dir, init?, default?, from?, append?}} (at least one field). Field directions: "request" (sent only), "response" (set from the response only — requires "from"), "both" (sent from its current value, then updated from the response — requires "from"). init (for sent fields): a literal, or "query:<param>" | "localStorage:<key>" | "sessionStorage:<key>". from (for received fields): a response dot-path (e.g. "data" or "meta.total"). append: true makes a list field grow (infinite scroll) instead of replacing. The definition is runtime-agnostic JSON; the server-side data-resolver reads the same shape.'
    ],

    // =========================================================================
    // API REGISTRY COMMANDS
    // =========================================================================
    
    'listApiEndpoints' => [
        'description' => 'Lists all registered external API endpoints, grouped by API. Can filter by specific API ID.',
        'method' => $__help_methods['listApiEndpoints'],
        'path_parameters' => ['apiId' => 'segments'],
        'parameters' => [
            'apiId' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Filter to show endpoints from only this API (URL segment or query param)',
                'example' => 'main-backend'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/listApiEndpoints [HTTP 200 operation.success] or GET /management/p/<projectId>/listApiEndpoints/main-backend [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'All API endpoints listed successfully',
            'data' => [
                'apis' => [
                    [
                        'apiId' => 'main-backend',
                        'name' => 'Main Backend API',
                        'description' => 'Our primary REST API',
                        'baseUrl' => 'https://api.example.com',
                        'auth' => [
                            'type' => 'bearer',
                            'tokenSource' => 'localStorage:apiToken'
                        ],
                        'keys' => [
                            'needed' => false,
                            'origin' => 'https://api.example.com',
                            'why' => null,
                            'preview' => ['saved' => false, 'origin' => null, 'sent' => false],
                            'build' => ['saved' => false, 'origin' => null, 'sent' => false]
                        ],
                        'endpointCount' => 2,
                        'endpoints' => [
                            [
                                'id' => 'contact-submit',
                                'name' => 'Submit Contact Form',
                                'path' => '/contact',
                                'method' => 'POST',
                                'fullUrl' => 'https://api.example.com/contact',
                                'description' => null,
                                'auth' => null,
                                'parameters' => [],
                                'requestSchema' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'name' => [
                                            'type' => 'string'
                                        ]
                                    ]
                                ],
                                'responseSchema' => null,
                                'responseBindings' => [],
                                'hasResponseBindings' => false,
                                'callableFrom' => 'both'
                            ]
                        ],
                        'created' => null,
                        'updated' => null
                    ]
                ],
                'apiCount' => 1,
                'totalEndpoints' => 2,
                'byMethod' => [
                    'GET' => 1,
                    'POST' => 1,
                    'PUT' => 0,
                    'PATCH' => 0,
                    'DELETE' => 0
                ],
                'can_set_keys' => true
            ]
        ],
        'error_responses' => [
            '404.api.error.not_found' => 'Specified API not found'
        ],
        'notes' => 'APIs and endpoints are defined per-project in data/api-endpoints.json. keys says of each API, and never a key: needed (a call to it sends an API key: its own authentication is one, or an endpoint\'s is); origin, the one server a key saved now would be for, or null with why (address_not_https, address_unreadable) when none can be saved; and for each set, preview (this installation) and build (carried by a build), whether a key is saved, for which server, and sent, whether calls carry it: a key saved for another server than the API\'s address is kept and not sent. The build set is told only to someone who may set the project\'s API keys (setApiKey), which can_set_keys says of the caller. Use {{call:fetch:@apiId/endpointId,...}} in interactions to call these endpoints. When the project\'s file of keys cannot be read, keys_unreadable says why: closed (the server does not let PHP read it) or not_json (it is not a JSON object). saved and sent are null then: nobody knows whether a key is saved. The field is there only then.'
    ],
    'listOAuthProviders' => [
        'description' => 'Lists the OAuth providers the installation offers, with this project\'s keys for each (the client id and whether a secret is stored, never the secret), the callback addresses each provider\'s console must know, and whether the routes the oauth-button wizard creates already exist. Drives the OAuth providers page and the oauth-button wizard\'s provider picker.',
        'method' => $__help_methods['listOAuthProviders'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/listOAuthProviders [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => '1 OAuth provider listed',
            'data' => [
                'providers' => [
                    [
                        'id' => 'github',
                        'name' => 'GitHub',
                        'console_url' => 'https://github.com/settings/developers',
                        'preset' => ['authorize_url' => 'https://github.com/login/oauth/authorize', 'token_url' => 'https://github.com/login/oauth/access_token', 'userinfo_url' => 'https://api.github.com/user', 'scope' => 'read:user user:email', 'userinfo_sub_path' => 'id', 'userinfo_email_path' => 'email'],
                        'scope' => 'read:user user:email',
                        'refresh_token_supported' => false,
                        'has_revoke_url' => false,
                        'credentials' => [
                            'preview' => ['client_id' => 'Ov23liExample', 'secret_set' => true],
                            'build' => ['client_id' => null, 'secret_set' => false]
                        ],
                        'credentials_status' => 'set',
                        'callback' => [
                            'preview_url' => 'https://<project-host>/p/<projectId>/auth/oauth/github/callback',
                            'path' => '/auth/oauth/github/callback'
                        ],
                        'resolver_count' => 2,
                        'setup' => [
                            'start_route_exists' => true,
                            'callback_route_exists' => true,
                            'fully_set_up' => true,
                            'start_route_path' => 'auth/oauth/github/start',
                            'callback_route_path' => 'auth/oauth/github/callback'
                        ]
                    ]
                ],
                'count' => 1,
                'can_manage' => true
            ]
        ],
        'error_responses' => [],
        'notes' => 'The providers belong to the installation: <secure>/management/config/oauth-providers.json when its operator has made that file, else the shipped oauth-providers.json.example beside it. No command writes either; the operator adds a provider by editing the file. An entry is offered only when its addresses are absolute https (http is accepted only in development) and its fields are well formed; a malformed entry is left out and the reason written to the PHP error log. An entry may carry a privacy_url: the provider\'s privacy policy, which a generated cookie or privacy policy links from its sign-in section; it is https even in development and may end in a fragment. preset is the entry as the list holds it. The keys belong to the project, in two sets per provider (see setOAuthCredentials): "preview", which the sign-in uses on this installation, and "build", which a build carries to the deployed site. credentials.build is answered only to whoever may call setOAuthCredentials; can_manage says which. credentials_status is "set" when the preview set holds a client id and a secret. callback.preview_url is the address to register in the provider\'s console for the preview, on the host the project\'s pages answer on: an installation that comes to give each project a host of its own changes it, and it is registered again; callback.path is the one to register on the deployed site\'s domain. resolver_count counts the routes whose OAuth resolver names this provider. When the project\'s file of keys cannot be read, keys_unreadable says why: closed (the server does not let PHP read it) or not_json (it is not a JSON object). secret_set is null then, and credentials_status unreadable. The field is there only then.'
    ],
    'setOAuthCredentials' => [
        'description' => 'Sets or clears one of this project\'s two key sets for an OAuth provider the installation offers: "preview" (the sign-in on this installation) or "build" (carried by a build to the deployed site). Writes only the project\'s data/oauth-secrets.json. The answer never contains the secret.',
        'method' => $__help_methods['setOAuthCredentials'],
        'destructive' => true,
        'parameters' => [
            'provider' => ['required' => true, 'type' => 'string', 'description' => 'The id of a provider the installation offers (listOAuthProviders lists them).', 'example' => 'github'],
            'set' => ['required' => true, 'type' => 'string', 'enum' => ['preview', 'build'], 'description' => '"preview": the keys the sign-in uses on this installation. "build": the keys a build carries to the deployed site.', 'example' => 'preview'],
            'client_id' => ['required' => 'conditional', 'type' => 'string', 'description' => 'The client id from the provider\'s console. Required unless clear is true. At most 512 printable ASCII characters, no space.', 'example' => 'Ov23liExample'],
            'client_secret' => ['required' => 'conditional', 'type' => 'string', 'description' => 'The client secret from the provider\'s console. Required the first time a set is saved; left out later, the stored secret is kept. At most 1024 printable ASCII characters, no space. Send it in the request body, never in the address.'],
            'clear' => ['required' => false, 'type' => 'boolean', 'description' => 'true removes this set (client id and secret).', 'example' => 'false']
        ],
        'example_post' => 'POST /management/p/<projectId>/setOAuthCredentials with body: {"provider":"github","set":"preview","client_id":"Ov23liExample","client_secret":"fictional-example-client-secret"} (fictional credentials) [HTTP 200 oauth.credentials.saved]',
        'success_response' => [
            'status' => 200,
            'code' => 'oauth.credentials.saved',
            'message' => 'The preview keys for \'github\' were saved',
            'data' => ['provider' => 'github', 'set' => 'preview', 'client_id' => 'Ov23liExample', 'secret_set' => true],
            'note' => '200 oauth.credentials.cleared: clear was true and the set is removed: data.client_id is null and data.secret_set false.'
        ],
        'error_responses' => [
            '400.validation.failed' => 'provider or set missing or invalid; client_id missing or malformed; client_secret malformed, or missing while no secret is stored for this set; or client_secret sent in the address — see errors[]',
            '404.oauth.provider.not_offered' => 'The installation does not offer this provider',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.invalid_json' => 'The project\'s data/oauth-secrets.json is not a JSON object, so it is not written over',
            '500.server.file_read_failed' => 'The project\'s data/oauth-secrets.json is there and could not be read, so it is not written over (on any system but Windows the code is 500 server.data_folder_closed, and data.folders names the folder)',
            '500.server.file_write_failed' => 'The project\'s data/oauth-secrets.json could not be written',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Answers oauth.credentials.cleared when clear is true. On this installation the sign-in reads the preview set only. A build carries the build set only, never the preview set; on the deployed server QS_OAUTH_<PROVIDER>_CLIENT_ID and QS_OAUTH_<PROVIDER>_CLIENT_SECRET come first (the provider id upper-cased, every other character folded to "_"). The installation itself never reads those variables. Each provider\'s console must know the callback address listOAuthProviders answers for the set.'
    ],

    'listStorageItems' => [
        'description' => 'List the project storage registry — every declared browser-storage key (localStorage / sessionStorage / cookie) with category, retention, its description in one language, and derived consentRequired — and what QuickSite itself keeps in a visitor\'s browser for the site (builtIn, read-only). Drives /admin/storage + the storageKey picker. The GDPR / cookie-consent data layer.',
        'method' => $__help_methods['listStorageItems'],
        'parameters' => [
            'lang' => ['required' => false, 'type' => 'string', 'description' => 'The language each description, and each builtIn entry\'s retention and description, is answered in, as that language\'s pages show it. Left out, the project\'s default language.', 'validation' => 'One of the project\'s languages (getLangList returns them)', 'example' => 'fr']
        ],
        'example_get' => 'GET /management/p/<projectId>/listStorageItems?lang=fr [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => [
                'items' => '[{id, scope, category, description?, retention?, setBy?, consentRequired, ...}]',
                'count' => 0,
                'builtIn' => '[{id: theme|record|oauth_session|oauth_user, name, scope, category, retention, description}]',
                'cookieSetters' => '[{value: server name, label: display name in lang}]',
                'scopes' => ['localStorage', 'sessionStorage', 'cookie'],
                'categories' => ['essential', 'functional', 'analytics', 'marketing'],
                'lang' => 'fr',
                'defaultLanguage' => 'en',
                'languages' => ['en', 'fr'],
                'languageNames' => ['en' => 'English', 'fr' => 'Français']
            ]
        ],
        'error_responses' => [
            '400.validation.unsupported_language' => 'lang is not one of the project\'s languages; errors[0].allowed lists what it takes'
        ],
        'notes' => 'For a cookie that names its setter, setBy is site or the server name. cookieSetters lists the declared outside servers and their labels in lang. A saved setter whose declaration is gone stays in setBy. consentRequired is derived (essential => false, else => true), never stored. The key VALUE is provided by the site visitor at runtime; the registry never holds it. Each language keeps its own description: an item is answered with description {lang: text} for the language asked, and without description when that language has none (another language\'s word is never answered in its place). On a one-language project the word is the one its pages read (default.json). builtIn lists what QuickSite itself keeps in a visitor\'s browser for this site, outside the registry and the consent rule, each only while it is kept: theme, the theme switch\'s key qs-theme-<projectId> in local storage, while the project\'s theme mode and its visitor toggle are both on (setThemeMode); record, the consent record cookie qsp_<projectId>_consent_prefs, while the site asks its visitors something (the consent layer on, and something to ask); oauth_session and oauth_user, the sign-in\'s two cookies, while a sign-in provider is offered. Each is essential, its name the one a browser shows, its retention and description the site\'s words in lang where it has them and QuickSite\'s otherwise. No command writes them: it is the one list the generated cookie page\'s table and the privacy page\'s browser section read.'
    ],
    'addStorageItem' => [
        'description' => 'Declare a new storage key in the project registry. id is the key name; scope + category required. Cookie scope accepts domain/path/secure/sameSite/setBy. description is each language\'s own word, as a {lang: text} map.',
        'method' => $__help_methods['addStorageItem'],
        'parameters' => [
            'id' => ['required' => true, 'type' => 'string', 'description' => 'Storage key name: no whitespace, and never __proto__ (a page\'s consent map would lose it, so it could be neither read under its category nor removed when the category is refused). With scope cookie it is the cookie\'s own name: never holding ;, , or =, and never starting with qs_ or qsp_ (in any letter case, behind __Host- or __Secure- too), the names of QuickSite\'s own cookies.', 'example' => 'cartSession'],
            'scope' => ['required' => true, 'type' => 'string', 'enum' => ['localStorage', 'sessionStorage', 'cookie'], 'description' => 'Where the browser keeps the key: localStorage, sessionStorage or cookie.'],
            'category' => ['required' => true, 'type' => 'string', 'enum' => ['essential', 'functional', 'analytics', 'marketing'], 'description' => 'What the key is for, which decides the consent it needs: essential (none), functional, analytics or marketing.'],
            'description' => ['required' => false, 'type' => 'string|object', 'description' => 'What the key is for, as {lang: text} (each language its own word), or as plain text, the default language\'s word. An empty text is no word.', 'validation' => 'Every language one of the project\'s (getLangList returns them)'],
            'retention' => ['required' => false, 'type' => 'string', 'description' => 'How long the key is kept, as text: a preset (session, 1d, 7d, 30d, 90d, 1y, persistent, signout), a duration written as a whole number from 1 to 9999 followed by a unit, d (days), w (weeks), mo (months) or y (years), such as 13mo, or any other text. A preset or a duration is shown as a word in each reader\'s language (the panel\'s, the cookie policy page\'s); any other text is kept and shown as written (the panel offers none, the presets and the durations, and keeps a key\'s other text when it saves). It is shown, never enforced.'],
            'setBy' => ['required' => false, 'type' => 'string', 'description' => 'Cookie only. Use site for this site, or the name or an address of a declared outside server. Empty or omitted clears the disclosure. On edit an existing outside setter may be kept even if its declaration is gone.'],
            'domain' => ['required' => false, 'type' => 'string', 'description' => 'Cookie scope only.'],
            'path' => ['required' => false, 'type' => 'string', 'description' => 'Cookie scope only.'],
            'secure' => ['required' => false, 'type' => 'boolean', 'description' => 'Cookie scope only.'],
            'sameSite' => ['required' => false, 'type' => 'string', 'enum' => ['Strict', 'Lax', 'None'], 'description' => 'Cookie scope only.']
        ],
        'example_post' => 'POST /management/p/<projectId>/addStorageItem with body: {"id":"cartSession","scope":"localStorage","category":"functional","description":{"en":"Saved cart"},"retention":"30d"} [HTTP 201 storage.created]',
        'success_response' => [
            'status' => 201,
            'code' => 'storage.created',
            'data' => [
                'item' => [
                    'scope' => 'localStorage',
                    'category' => 'functional',
                    'retention' => '30d',
                    'id' => 'cartSession',
                    'consentRequired' => true,
                    'description' => [
                        'en' => 'Saved cart'
                    ]
                ]
            ]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.required' => 'id is missing.',
            '400.validation.invalid' => 'A field is refused; errors[] names each with its reason, and what it expects where that applies: the id (whitespace, or the reserved name; for a cookie, a ;, , or = in it, or a name starting with qs_ or qsp_, reason reserved), scope, category, description (a language that is not one of the project\'s: reason not_a_project_language, allowed listing them), retention, setBy or sameSite. Nothing was written.',
            '409.storage.duplicate' => 'An item with this id already exists; use editStorageItem. data.id names it.',
            '400.validation.invalid_format' => 'A word of the description clashes with the shape of a words file (a word where a group of words is, or a group where a word is), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, and errors[] and data.collisions name each clash. Nothing was written: the registry and every words file are as they were.',
            '500.server.file_write_failed' => 'A words file could not be written (500 server.internal_error when the words could not be encoded). What the command had written is put back.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the storage registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Writes data/storage.json. consentRequired is derived from category.'
    ],
    'editStorageItem' => [
        'description' => 'Update (replace-all on the registry fields) and optionally rename a storage item. Pass newId to rename. Read the current entry first if you want a field-level merge. The description is each language\'s own word, and an edit touches only the languages it names.',
        'method' => $__help_methods['editStorageItem'],
        'parameters' => [
            'id' => ['required' => true, 'type' => 'string', 'description' => 'Existing key name.'],
            'newId' => ['required' => false, 'type' => 'string', 'description' => 'New key name (rename). The same rule as addStorageItem\'s id: no whitespace, never __proto__, and for a cookie the rule of its name.'],
            'scope' => ['required' => true, 'type' => 'string', 'enum' => ['localStorage', 'sessionStorage', 'cookie'], 'description' => 'Where the browser keeps the key: localStorage, sessionStorage or cookie.'],
            'category' => ['required' => true, 'type' => 'string', 'enum' => ['essential', 'functional', 'analytics', 'marketing'], 'description' => 'What the key is for, which decides the consent it needs: essential (none), functional, analytics or marketing.'],
            'description' => ['required' => false, 'type' => 'string|object', 'description' => 'What the key is for, as {lang: text}: each language named gets its word, and an empty text removes that language\'s word alone. Plain text is the default language\'s word (empty: that word removed). Left out, every language keeps its word, a rename included.', 'validation' => 'Every language one of the project\'s (getLangList returns them)'],
            'setBy' => ['required' => false, 'type' => 'string', 'description' => 'Cookie only. Use site for this site, or the name or an address of a declared outside server. Empty or omitted clears the disclosure. On edit an existing outside setter may be kept even if its declaration is gone.'],
            'retention' => ['required' => false, 'type' => 'string', 'description' => 'How long the key is kept, as text: a preset (session, 1d, 7d, 30d, 90d, 1y, persistent, signout), a duration written as a whole number from 1 to 9999 followed by a unit, d (days), w (weeks), mo (months) or y (years), such as 13mo, or any other text. A preset or a duration is shown as a word in each reader\'s language (the panel\'s, the cookie policy page\'s); any other text is kept and shown as written (the panel offers none, the presets and the durations, and keeps a key\'s other text when it saves). It is shown, never enforced. Left out, it is cleared.'],
            'domain' => ['required' => false, 'type' => 'string', 'description' => 'Cookie scope only.'],
            'path' => ['required' => false, 'type' => 'string', 'description' => 'Cookie scope only.'],
            'secure' => ['required' => false, 'type' => 'boolean', 'description' => 'Cookie scope only.'],
            'sameSite' => ['required' => false, 'type' => 'string', 'enum' => ['Strict', 'Lax', 'None'], 'description' => 'Cookie scope only.']
        ],
        'example_post' => 'POST /management/p/<projectId>/editStorageItem with body: {"id":"cartSession","scope":"localStorage","category":"functional","retention":"90d"} [HTTP 200 storage.updated]',
        'success_response' => [
            'status' => 200,
            'code' => 'storage.updated',
            'data' => [
                'item' => [
                    'scope' => 'localStorage',
                    'category' => 'functional',
                    'retention' => '90d',
                    'id' => 'cartSession',
                    'consentRequired' => true
                ],
                'renamedFrom' => null
            ]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '404.storage.not_found' => 'No item with this id. data.id names it.',
            '409.storage.duplicate' => 'newId is already taken. data.id names it.',
            '400.validation.invalid' => 'A field is refused; errors[] names each with its reason, and what it expects where that applies (a description language that is not one of the project\'s: reason not_a_project_language, allowed listing them). A newId, or the id kept, is held to the rule of addStorageItem\'s id, the rule of a cookie\'s name included. Nothing was written.',
            '400.validation.required' => 'Storage item id is required.',
            '400.validation.invalid_format' => 'A word of the description clashes with the shape of a words file (a word where a group of words is, or a group where a word is), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, and errors[] and data.collisions name each clash. Nothing was written: the registry and every words file are as they were.',
            '500.server.file_write_failed' => 'A words file could not be written (500 server.internal_error when the words could not be encoded). What the command had written is put back.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the storage registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Cookie-only fields (domain, path, secure, sameSite, setBy) are read when scope is cookie, and dropped otherwise. renamedFrom holds the old id after a rename and null otherwise. A rename carries every language\'s description to the new key. item.description echoes the words written.'
    ],
    'deleteStorageItem' => [
        'description' => 'Remove a storage item from the project registry.',
        'method' => $__help_methods['deleteStorageItem'],
        'parameters' => [
            'id' => ['required' => true, 'type' => 'string', 'description' => 'The key name of the item to remove (listStorageItems gives them).']
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteStorageItem with body: {"id":"cartSession"} [HTTP 200 storage.deleted]',
        'success_response' => [
            'status' => 200,
            'code' => 'storage.deleted',
            'data' => ['id' => 'cartSession']
        ],
        'error_responses' => [
            '404.storage.not_found' => 'No item with this id. data.id names it.',
            '400.validation.required' => 'Storage item id is required.',
            '500.server.operation_failed' => 'Failed to write the storage registry.'
        ],
        'notes' => 'Does not check in-use references: scanStorageUsage surfaces dangling reads. Also clears the item description key from translate/.'
    ],
    'scanStorageUsage' => [
        'description' => 'Scan the build for storage-key references and reconcile against the declared registry. Triggered, warn-style check (not blocking). Walks structures (data-storage-* attrs + saveToken/store/clearToken chains), api-endpoints auth sources, page-events handler chains, and state-store init. Buckets keys into ok / incomplete (used but undeclared) / dangling_read (read but never written) / orphan (declared but unreferenced).',
        'method' => $__help_methods['scanStorageUsage'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/scanStorageUsage [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['buckets' => '{ok, incomplete, dangling_read, orphan: [{id, declared, inferredScope, writers, readers, clearers}]}', 'counts' => '{ok, incomplete, dangling_read, orphan}']
        ],
        'error_responses' => [],
        'notes' => 'Read-only. Drives the /admin/storage Scan view; incomplete keys get a one-click Declare (addStorageItem with inferred scope). Dangling reads are flagged, not auto-removed.'
    ],

    'generateConsentLayer' => [
        'description' => 'Generate (or re-generate) the consent banner + popup structures from the registry and enable the consent layer (data/consent.json enabled=true). Writes templates/model/json/consent-banner.json + consent-popup.json — one popup row per category a visitor can choose, a category with no declared key marked hidden; on a page a row shows exactly while its category has a declared key, so a category declared later brings its row with it — and seeds the textKeys\' words in every language the site\'s pages read, only where a key has no text, so an edited text is never replaced (the words come from <secure>/src/translations/<lang>.json; a language with no file there takes English\'s). The banner links to the cookie-policy route recorded in consent.json (owned by generateCookiePolicy). Then the cookie page, when it exists and holds its generated blocks, has them written again as generateCookiePolicy writes them (never a rebuild), so its consent parts - the way back to the preferences, the consent record\'s row - are on it with the layer; a page at that route that holds none of its blocks is left as it is. The structures render globally like menu/footer and are styleable/editable in the visual editor.',
        'method' => $__help_methods['generateConsentLayer'],
        'destructive' => true,
        'parameters' => [
            'askAgain' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Ask every visitor again: the consent version in data/consent.json goes up by one, so no recorded choice counts any more (the banner shows again and, until the visitor chooses, every non-essential category is refused). A change to a category\'s declared keys already asks again for that category by itself; this is for a change the keys do not show (a retention, a purpose, the policy).',
                'example' => 'true',
                'default' => false
            ],
            'essentialBanner' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Show a banner on a site that declares only essential keys, which otherwise shows none as it has nothing to ask. It is not mandatory. True and false are both stored in data/consent.json, and leaving it out keeps what is stored. It governs that case alone: it has no effect while a non-essential key is declared, and a banner shows then whatever the answer. The stored value is false until set.',
                'example' => 'true'
            ],
        ],
        'example_post' => 'POST /management/p/<projectId>/generateConsentLayer [HTTP 200 success] or POST /management/p/<projectId>/generateConsentLayer with body: {"askAgain": true} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['translationsRemoved' => [], 'categories' => '[declared non-essential categories]', 'languagesSeeded' => '{lang: keysAdded}', 'languagesFailed' => '["fr"] (present only when a translation file could not be written; the layer is written)', 'policyRoute' => 'string|null', 'enabled' => true, 'version' => 'int (the consent version now)', 'askedAgain' => 'bool', 'asks' => 'bool (whether the site asks its visitors anything: false means no banner shows)', 'essentialBanner' => 'bool (the answer stored)', 'policyRefreshed' => 'bool (the cookie page\'s blocks were written again)', 'policyBlocks' => '{id: written|replaced|removed|absent} (present only when policyRefreshed is true: what happened to each of the cookie page\'s blocks, as generateCookiePolicy answers blocks)']
        ],
        'error_responses' => [
            '500.server.file_write_failed' => 'The translation file could not be written.',
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.invalid_type' => 'askAgain or essentialBanner is not a boolean (for essentialBanner, null and an empty string are not one). errors[0] names the field. Nothing was written.',
            '400.validation.invalid_format' => 'Writing the cookie page again: an item description still kept in the registry itself (an older registry) clashes with the shape of a words file, as generateCookiePolicy answers it. Nothing was written.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the consent layer structure files, or the cookie page written again.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'When a Cookies page is refreshed, translationsRemoved lists the unchanged starting words removed, by translation file name without its extension. Idempotent. The consent rule only applies once this enables the layer: then a value the site\'s storage verbs store is written, read and kept only while the visitor consents to its key\'s category (an essential key always, an undeclared one never), and a refused category\'s declared keys are deleted from the browser when the choice refuses it and at every page load. A consent counts only while its category\'s fingerprint - the consent version and the category\'s declared keys - is the one recorded with the choice, so a key added to, moved into or out of, or removed from a category asks the visitor again for that category. The page carries the fingerprints (a build precomputes them: rebuild after a registry change). Once generated, the layer stays on: no command turns it off, so a site that declares a non-essential key keeps asking its visitors. A site that declares only essential keys has nothing to ask and shows no banner unless essentialBanner asks for one; the answer says so through asks, and the message states it. On such a site qs.js removes a visitor\'s consent record at each page load, as the policy no longer lists that cookie: a choice an author\'s own script makes through QS.setConsent() lasts until the next page load and fails towards no consent, and declaring the key or setting essentialBanner keeps it. A consent system of the author\'s own, with its own cookie, is untouched. That is no off switch: the rule still holds there (an undeclared key is still refused), both structure files are still written, and declaring a non-essential key brings the banner and its popup row back by itself, on the next page load, with no generation again (a build at its next build). The page reads this from window.QS_CONSENT\'s asks. askAgain is accepted on such a site and raises the version, with nobody to ask until a banner shows. The cookie page follows the same way: its consent parts, written while the layer is on, show while the site asks and hide while it asks nothing, at each page load. Running this again refreshes the banner and the popup, writes the cookie page\'s blocks again, and leaves the layer on. It does not need generateCookiePolicy before or after it. Drives the /admin/storage "Generate consent layer" button, its "Ask visitors again" box and its "Create a banner anyway" box.'
    ],

    'generateCookiePolicy' => [
        'description' => 'Write the cookie page\'s blocks at an author-chosen route: a deterministic table built from the storage registry (one row per declared key) and from what QuickSite itself keeps in a visitor\'s browser for the site (listStorageItems\' builtIn), with the page\'s title and intro, the way back to the cookie preferences, the line that stands for an empty table, the note on a name\'s prefix and the sign-in providers\' privacy links. Each block is one node the generator marks as its own (a generatedBy key on the node, which nothing draws): on a page that exists, only the blocks change, and every other node on it is the author\'s and stays. Seeds the words the blocks show in every language the pages read, only where a key has no text, so an edited text is never replaced (the words come from <secure>/src/translations/<lang>.json; a language with no file there takes English\'s): the keys the blocks name, the page\'s title (page.titles.<route>) from the policy\'s own title word, and a key\'s retention when it is a preset or a duration (consent.policy.retention_<value>: a preset\'s word, or the duration\'s unit counted in each language, such as 13 months); no word the page does not show. A retention held as any other text is shown as written. Records the route in data/consent.json with what was written, so getConsentStatus can say when the page no longer matches the settings, and points the banner\'s link at the route, adding the link to a banner generated before the page (its link node alone: the rest of the banner, an author\'s edits included, stays). Per-item descriptions are not seeded here: they live in translate/ under storage.desc.<id>, authored via the storage registry and resolved live.',
        'method' => $__help_methods['generateCookiePolicy'],
        'parameters' => [
            'route' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Route to host the cookie page (1-5 lowercase literal segments). A route that does not exist is created, its missing parents with it. On a route that exists, a page that holds this page\'s blocks is written again with no confirmation; a page that holds none of them (an empty page included), and a rebuild, need overwrite, else the command answers 409.',
                'example' => 'cookies'
            ],
            'overwrite' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Accept that the page at a route that exists changes: needed when it holds none of this page\'s blocks yet (they are added to it; an empty page is written whole), and with rebuild. Without it the command refuses rather than touch the page, so the caller can re-send with overwrite:true once it knows.',
                'example' => 'true',
                'default' => false
            ],
            'rebuild' => [
                'required' => false,
                'type' => 'boolean',
                'description' => 'Write the whole page anew, as on a new route: one main element holding the blocks, every node of the author\'s on the page dropped. On a route that exists it needs overwrite. For a page an older generation wrote whole (olderPage), or to start again.',
                'example' => 'true',
                'default' => false
            ],
        ],
        'example_post' => 'POST /management/p/<projectId>/generateCookiePolicy with body: {"route":"cookies"} [HTTP 200 success] or {"route":"cookies","overwrite":true,"rebuild":true} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => [
                'translationsRemoved' => [],
                'route' => '/cookies',
                'overwritten' => false,
                'rebuilt' => false,
                'blocks' => ['title' => 'written', 'intro' => 'written', 'preferences' => 'written', 'table' => 'written', 'none' => 'absent', 'prefix-note' => 'written', 'oauth' => 'absent'],
                'rows' => 'int (the registry keys listed)',
                'builtIn' => '["qsp_<projectId>_consent_prefs"] (the names of what QuickSite itself keeps now: the consent record only while the site asks)',
                'asks' => 'bool (the site asks its visitors something now: the consent layer on and something to ask)',
                'consentParts' => 'bool (the consent parts were written: the consent layer is on)',
                'languagesSeeded' => '{lang: keysAdded} (the page\'s title counts as one key)',
                'languagesFailed' => '["fr"] (present only when a translation file could not be written; the page is written)',
                'olderPage' => 'true (present only when the page holds none of this page\'s blocks but carries its classes, as a page an older generation wrote whole)'
            ]
        ],
        'error_responses' => [
            '500.server.file_read_failed' => 'A sign-in route takes its provider from the address and data/oauth-secrets.json could not be read. No page was written (server.data_folder_closed where the server can name the closed folder).',
            '500.server.invalid_json' => 'A sign-in route takes its provider from the address and data/oauth-secrets.json holds no JSON object. No page was written.',
            '500.server.file_write_failed' => 'The translation file could not be written.',
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.required' => 'A route is required for the cookie-policy page.',
            '400.validation.invalid_type' => 'overwrite or rebuild says neither yes nor no: errors[0].field names it. Nothing was written.',
            '400.route.invalid' => 'Route must have 1-5 segments.',
            '400.route.invalid_segment' => 'A route segment is not a lowercase literal.',
            '400.validation.invalid_format' => 'An item description still kept in the registry itself (an older registry, moved into the words files before the page is built) clashes with the shape of a words file: the message is the clash\'s own words, as setTranslationKeys gives them. Nothing was written.',
            '400.validation.unsafe_param' => 'A block about to be written holds an attribute the write gate refuses (a value the author set elsewhere, such as a provider\'s privacy link with a disallowed URL scheme: only http, https, mailto, tel); errors[0] names the node and the attribute, and gives the reason. Nothing is written.',
            '409.api.error.conflict' => 'The route does not exist, and an alias has its address, or that of a parent the call would make: it would hide the page. data holds route and alias. Nothing was written. Delete the alias first (deleteAlias), or choose another route.',
            '409.route.exists' => 'The route exists, overwrite is not true, and either its page holds none of this page\'s blocks (an empty page included) or rebuild is asked: re-send with overwrite:true. data holds route, exists, needsConfirm and rebuild (what the confirmation accepts: the blocks added to the page, or the page rebuilt). Nothing was written.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the cookie-policy page structure.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'translationsRemoved lists the unchanged starting words removed after the policy blocks changed, by translation file name without its extension. An unreadable source prevents removal. The page is written from the settings and from what QuickSite can see of the site: it is not legal advice, and a script the author wrote or an embedded service may keep what the registry does not declare. Read it, and check it covers the site. THE BLOCKS, in the page\'s order: title; intro; preferences, a "Change my cookie preferences" button right under the intro that reopens the consent popup (withdrawing consent must be as easy as giving it; an ordinary node marked data-consent-action="customize", which qs.js answers on any page with a consent popup); table; none, the line that stands for an empty table; prefix-note, one sentence on the prefix of a name the table lists; oauth, the sign-in providers\' privacy links. blocks answers each block id, in that order, with what happened to it: written (added, or written with the whole page), replaced, removed (on the page, nothing to say any more) or absent (nothing to say, not on the page). A GENERATION ON A PAGE THAT EXISTS changes the blocks alone: a block found anywhere on the page is replaced where it stands, its own class kept as the page has it (a block restyled by a class keeps its look; nothing else of it is kept); a block with nothing to say any more is removed; a missing one is inserted after the nearest of its blocks before it on the page, else before the nearest after it, else at the end of the page\'s first top-level main element (at the top level when it has none); a second node carrying a block\'s mark (a copy the author made) loses the mark and stays as the author\'s. The page class qs-cookie-policy-page is added to the first top-level main element when missing, and no class is removed. Every other node stays. Words in use or edited by an author are kept. The note an older generation closed the page with is removed. A new route, an empty page ([]) and rebuild get the whole page: main.container.qs-cookie-policy-page holding the blocks. overwritten is true when the route existed, rebuilt when a page that held nodes was rebuilt. olderPage says the page holds none of this page\'s blocks but carries its classes, as a page an older generation wrote whole: its nodes are kept as the author\'s and the blocks added beside them, until it is rebuilt once. THE CONSENT PARTS - the preferences, the consent record\'s row and a prefix note only that row needs - are written whenever the consent layer is on (consentParts), each carrying data-consent-asks: qs.js shows them while the site asks its visitors something and hides them at each page load while it asks nothing, so a key declared later shows them with no generation again. With no layer nothing would hide them, and nothing opens the preferences or sets a record: they are not written. generateConsentLayer writes the blocks again, so they appear with the layer. When the consent record\'s row is the table\'s only row, the table carries data-consent-asks too, and the none line beside it, valued false and written hidden, takes its place on a site that stops asking. With no row at all, the none line alone says the registry declares no browser storage: declares, because third-party embeds and hand-written scripts are not in the registry. The Set by column appears when a declared cookie names its setter. It shows This site for site and for the built-in entries, the translated outside server name when available, or its address. Other cells in that column are empty. THE TABLE lists every key the storage registry declares, under the name a browser shows (qsp_<projectId>_<key> for a key in local or session storage), and what QuickSite itself keeps (listStorageItems\' builtIn, the same list): the theme switch\'s key qs-theme-<projectId> in local storage when the project\'s theme mode and its visitor toggle are both on (setThemeMode); the consent record, qsp_<projectId>_consent_prefs, while the consent layer is on (shown while the site asks); and, when the privacy-link section lists a provider, the sign-in\'s two cookies, qs_oauth_session and qsp_<projectId>_qs_oauth_user: essential, needing no consent, written as they are named by the code that sets them. Each row is the registry and the settings when the page is generated: a key declared or changed, the theme switch turned on or off, a sign-in route added, the consent layer turned on - the page follows when it is generated again, and getConsentStatus\'s policyStale says when it no longer matches. The privacy-link section lists the OAuth providers the project\'s sign-in routes use - for a route that takes its provider from the address, every provider the installation offers that the project has keys for, in either set - each named as the installation\'s provider list names it and linked to its privacy_url (listed by name when it has none); a provider the list does not offer is not listed. Pairs with generateConsentLayer (which links the banner to this route).'
    ],

    'getConsentStatus' => [
        'description' => 'Current consent-layer state for the project in the URL marker: whether it is enabled, whether the banner/popup structures are generated, the recorded cookie-policy route, whether that route still exists, whether the cookie page no longer matches the settings, whether it holds anything of the author\'s beside its blocks, whether the site asks its visitors anything, and the author\'s answer for a site with only essential keys. Read-only; drives the /admin/storage consent layer dialog and its cookie page section (Generate, Update, Delete, and the line saying the page no longer matches the settings).',
        'method' => $__help_methods['getConsentStatus'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getConsentStatus [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['enabled' => true, 'generated' => true, 'policyRoute' => '/cookies', 'policyRouteExists' => true, 'policyStale' => false, 'policyOwnParts' => false, 'asks' => true, 'essentialBanner' => false]
        ],
        'error_responses' => [],
        'notes' => 'policyRouteExists=false with a non-null policyRoute means the page was deleted manually (stale reference). policyStale is true when the cookie page\'s blocks a generation would write now differ from those the last one wrote (a key declared or changed, the theme switch turned on or off, a sign-in route added, the consent layer turned on), false when they match, and null when there is no page or no generation recorded what it wrote: generateCookiePolicy writes the page again. policyOwnParts is true when the cookie page holds anything of the author\'s beside its generated blocks, so deleteCookiePolicy keeps the page and its route; false when it holds nothing else; null with no page. asks is true when a non-essential key is declared or essentialBanner is true, and false means no banner shows; it is answered whether or not the layer is enabled.'
    ],

    'deleteCookiePolicy' => [
        'description' => 'Delete the generated cookie page (the route recorded in consent.json): its blocks are taken out, and the route and its page go when nothing of the author\'s is left on it; a page holding the author\'s own parts beside the blocks (a page the blocks were added to) keeps them, and its route. The recorded route is cleared either way, and the banner\'s link to it taken away (its link node alone: the rest of the banner stays). No body — the route is read from consent.json so an unrelated route can not be deleted by accident.',
        'method' => $__help_methods['deleteCookiePolicy'],
        'parameters' => [],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteCookiePolicy [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['translationsRemoved' => [], 'route' => '/cookies', 'routeDeleted' => true, 'pageKept' => false]
        ],
        'error_responses' => [
            '400.consent.no_policy_route' => 'No cookie-policy route is configured for this project.',
            '500.server.operation_failed' => 'The page kept could not be written without the blocks.'
        ],
        'notes' => 'translationsRemoved lists the unchanged starting words removed after the policy blocks changed, by translation file name without its extension. An unreadable source prevents removal. Nothing of the author\'s is left when the page holds no text, no placed component and no element but empty wrappers (main, div, section, article, header, footer, aside, nav); a node copied from a block counts as the author\'s. routeDeleted is true when the route and its page files went (parent routes stay); pageKept when the page stays without the blocks, and its route with it (getConsentStatus\'s policyOwnParts says which beforehand); both are false when the route was already gone (stale reference cleared). It only removes content, so neither the size cap nor the storage quota refuses it.'
    ],

    'getPrivacyStatus' => [
        'description' => 'Full privacy-helper state for /admin/privacy: the privacy registry (collected data, each outside server\'s declaration, the page\'s settings - who runs the site, what the servers keep, the supervisory authority, cookieSection - and privacyRoute) joined with a live scan of the API registry (data/api-endpoints.json) for outbound data atoms — (endpoint, field) pairs from declared parameters + requestSchema.properties (response schemas ignored) — plus every outside server the site names, once each (the API registry\'s base addresses, what its pages, stylesheet and head load from or link to: listSiteSources, and the notice link\'s server), coverage (unmapped atoms, body-bearing endpoints with no request schema, outside servers not declared), the cookie-page cross-link signal, the supervisory authorities an author picks from, the classic logs sentences as the page would write them, whether the generated page still matches the settings, and whether it holds anything of the author\'s beside its blocks. Read-only; the scan never guesses undeclared fields.',
        'method' => $__help_methods['getPrivacyStatus'],
        'parameters' => [
            'lang' => ['required' => false, 'type' => 'string', 'description' => 'The language the collected data\'s label and purpose, the authorities\' countries, names, addresses and notes, and the classic logs sentences are answered in, as that language\'s pages show them. Left out, the project\'s default language.', 'validation' => 'One of the project\'s languages (getLangList returns them)', 'example' => 'fr']
        ],
        'example_get' => 'GET /management/p/<projectId>/getPrivacyStatus?lang=fr [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => [
                'lang' => 'fr',
                'defaultLanguage' => 'en',
                'languages' => ['en', 'fr'],
                'languageNames' => ['en' => 'English', 'fr' => 'Français'],
                'collectedData' => '[{id, label, purpose}]',
                'hosts' => '[{host, kind:site|self|third-party|null, apiIds, found:{sources, kinds, loads, structs}|null, notice, retention?, name?, privacyUrl?, names?}]',
                'endpoints' => '[{apiId, endpointId, key, name, method, path, baseUrl, host, fields:[{field, datum|null}], undeclaredBody}]',
                'coverage' => '{totalAtoms, mappedAtoms, unmappedAtoms, unmapped:[{endpoint,field}], undeclaredEndpoints:[{endpoint,method}], unclassifiedHosts, undeclaredHosts:[host], complete}',
                'authSeed' => '{oauth:{wired, providers:[{name,url}], collectedSuggestions}, magicLink:{wired, collectedSuggestions}}',
                'privacyRoute' => 'string|null',
                'privacyRouteExists' => 'bool',
                'cookieSection' => 'auto|omit',
                'cookie' => '{policyRoute, policyRouteExists}',
                'operator' => '{name, contact, noticeUrl, kind: natural|legal|null, ownNoticeWords, noticeLabel: {lang: word}}',
                'logs' => '{mode: classic|custom|null, retention: string|null, custom: {lang: word}}',
                'authority' => 'string|null (the chosen authority\'s id)',
                'authorities' => '[{id, country, official, name, url, note|null, unverified}]',
                'logsPreview' => 'string (the classic sentences in full, in lang)',
                'stale' => 'true|false|null',
                'pageOwnParts' => 'true|false|null'
            ]
        ],
        'error_responses' => [
            '400.validation.unsupported_language' => 'lang is not one of the project\'s languages; errors[0].allowed lists what it takes'
        ],
        'notes' => 'Drives the /admin/privacy page. An atom = a (endpoint, field) the site is configured to send outward; map it to a collected datum to cover it. undeclaredBody flags POST/PUT/PATCH endpoints with no requestSchema. hosts lists each outside server once, under its name (lower case, a port kept): first those the API registry\'s base addresses name (apiIds), then those the site\'s sources name, then the notice link\'s server, then a declared server nothing names any more (a server declared site is listed with the others, so its declaration can be seen and changed, and is never among the undeclared); found says what the sources ask of it (how many, by kind, when: load, play, click or share, in which structures), null when none does; notice is true for the server setPrivacyOperator\'s noticeUrl points to, which is listed, and is among the undeclared until declared, as a server the pages name. What the two policy generators wrote on their pages is not read: a server only a policy page names (a provider\'s or a third party\'s privacy policy, the authority\'s site) needs no declaration. A server declared self answers retention, its own (null when its logs are kept as long as the site\'s); a third party answers name (the registry\'s), privacyUrl, and names, its name as each language\'s pages show it (\'\' where a language has none yet). An endpoint\'s host is its base address\'s server, null when that address names none (the site\'s own). coverage.unclassifiedHosts counts the servers with no declaration and undeclaredHosts names them; unknownRowSources counts row-bound addresses whose destination the scan cannot determine. complete requires every atom to be mapped, every body endpoint to have a schema, every server to be declared and no unknown row destinations. Each language keeps its own label and purpose: a datum with none in the language asked answers \'\' (another language\'s word is never answered in its place); on a one-language project the words are the ones its pages read (default.json). operator and logs answer the page\'s settings (setPrivacyOperator, setPrivacyLogs): logs.retention is classic\'s, or the one custom was chosen over; custom is each language\'s text as its pages show it (\'\' where none). ownNoticeWords is true while the notice link reads the author\'s words: noticeLabel then gives each language\'s (\'\' where none), and \'\' in every language once they are given up, the default words reading. authority is the chosen id (setPrivacyAuthority), null when none; authorities is the list it takes an id of, each entry\'s country, name, address and note in lang (English when the entry has none in it), its official name, and unverified, true when its name and address are the European Data Protection Board\'s alone, not confirmed on the authority\'s own site. logsPreview is the classic sentences as the page would write them in lang, the site\'s own words where it has them and QuickSite\'s otherwise, with the retention held (30 days when none): nothing is written. stale is true when the privacy page\'s blocks a generation would write now differ from those the last one wrote, false when they match, and null when there is no page or no generation recorded what it wrote. pageOwnParts is true when the privacy page holds anything of the author\'s beside its generated blocks, so deletePrivacyPolicy keeps the page and its route; false when it holds nothing else; null with no page.'
    ],

    'listSiteSources' => [
        'description' => 'Every source of the site: each address a visitor\'s browser may ask a server for because of the site (a picture, a video or a sound, a frame, a stylesheet, a font, where a link or a form leads), listed where a page draws it, as internal or outside, with when it is asked for. Read from the site as it is written, at each call: each page\'s structure, the menu, the footer and the consent layer\'s two parts, a placed component followed as a page draws it (so an address a page hands a component is the address listed, and a component placed nowhere is no source of the site), then the stylesheet (each url() and @import) and the head (the stylesheet\'s link, the icon, each link-preview picture). Nothing is stored, so an address edited later leaves no stale answer. A repeated template is read once. A row-bound address is dynamic, and its destination may be unknown. THE RULE: an address is outside when it is absolute (http://, https:// or //) and its server is not one of the site\'s own (a server declared site with setPrivacyHost); a relative address, and one starting with a single /, never is.',
        'method' => $__help_methods['listSiteSources'],
        'url_structure' => '/management/p/<projectId>/listSiteSources?struct={struct?}',
        'parameters' => [
            'struct' => ['required' => false, 'type' => 'string', 'description' => 'One structure alone, named as the visual editor names it: page-<route>, menu, footer, consent-banner, consent-popup, stylesheet, head; or component-<name>, a component\'s own file as it stands (its slots unfilled). Left out, the whole site.', 'example' => 'menu']
        ],
        'example_get' => 'GET /management/p/<projectId>/listSiteSources (the whole site) [HTTP 200 operation.success] or GET /management/p/<projectId>/listSiteSources?struct=menu (one structure) [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'data' => [
                'sources' => '[{struct, node, component, componentNode, element, attribute, address, host, outside, origin, kind, loads, dynamic, apiHost}]; a source of the stylesheet has selector, property, media and atRule, its element and attribute null (an inline style: attribute "style" and property); a link-preview picture has page (its route, null for the site\'s own); an attribute a list fills has bound and a null address; a video or a sound has player (video or audio); a link a click follows from an a or an area element has newTab; an address naming a word of the site has word and languages',
                'hosts' => '[{host, declared: site|self|third-party|null, outside, sources, kinds: {<kind>: count}, loads: [...], structs: [...]}]: each server the sources name, in the order they first name it',
                'counts' => '{sources, internal, outside, unknown, dynamic, outsideByKind: {<kind>: count}, internalByOrigin: {<origin>: count}}',
                'siteHosts' => '[...] the servers declared as the site itself (setPrivacyHost, kind site): an address on one of them is internal',
                'structures' => '[...] every structure of the site, by name',
                'struct' => 'string|null, the structure asked for'
            ]
        ],
        'error_responses' => [
            '400.validation.invalid' => 'struct is empty or not a text',
            '404.file.not_found' => 'The project has no structure of that name; data.structures lists the ones it has'
        ],
        'notes' => 'Read-only. struct and node are what the visual editor\'s selection reads (data-qs-struct, data-qs-node): a node a placed component draws is numbered as the page draws it, component then naming the component and componentNode the node that places it; the stylesheet and the head have no node. address is as written, host its server (null when it names none). outside is true or false, or null when a value written later decides (the address starts with a run-time value, or with a slot of a component read in its own file, or names a word no language holds). origin, for an internal source: media (under /assets/), page (one of the site\'s routes, in any of its languages, and the language switch), engine (under /style/ or /scripts/), other. kind: picture, media (a video or a sound, its source and track), frame, script, style, font, link. loads: load (with the page), play (a video or audio whose preload is none and that does not start by itself), click (a link, a form\'s address), share (a link-preview picture: another site fetches it when a link to the page is shared there). dynamic: the address holds {{param:...}} or {{resolved:...}}, or a list\'s data fills the attribute (data-bind with data-bind-attr); apiHost is then the server of the API whose answer fills it, when a resolver of the page\'s route exposes that name and its API is registered with an absolute address. player names the element that plays a video or a sound, video or audio (a source or a track says it through its parent). newTab is true when the link opens another tab or window (a target other than _self, _parent and _top). An address naming a word of the site ({{word:KEY}}, filled in the page\'s language) is listed as each language draws it, once per distinct address: word is the key it names, languages the languages whose word gives this address; when no language holds the word it is listed once as written, outside null and languages empty. The stylesheet and the head fill no word. Not sources, as nothing is asked of a server for them: an empty address, a fragment, mailto:, tel: and data:; a cite, and a link element a browser never fetches (canonical, alternate), are left out the same way, and a base element is not followed. hosts[].declared is the privacy registry\'s word for that server (setPrivacyHost); getPrivacyStatus counts the outside servers it does not declare, leaving out what the two policy generators wrote on their pages (this command lists it).'
    ],

    'setCollectedDatum' => [
        'description' => 'Create or update a "data collected" entry in data/privacy.json. The id is a stable slug (atoms map to it); label + purpose are prose stored in translate/ under privacy.collected.<id>.label / .purpose, each language keeping its own: a call writes one language\'s words and leaves every other language\'s as they are. Editing label/purpose is live (no regenerate).',
        'method' => $__help_methods['setCollectedDatum'],
        'parameters' => [
            'id' => ['required' => true, 'type' => 'string', 'description' => 'Stable slug: letters, numbers, hyphens, underscores.'],
            'label' => ['required' => true, 'type' => 'string', 'description' => 'Display name in lang, e.g. "Email address".'],
            'purpose' => ['required' => false, 'type' => 'string', 'description' => 'What you do with it, in lang (empty removes that language\'s purpose).'],
            'lang' => ['required' => false, 'type' => 'string', 'description' => 'The language the label and purpose are written in. Left out, the project\'s default language.', 'validation' => 'One of the project\'s languages (getLangList returns them)', 'example' => 'fr']
        ],
        'example_post' => 'POST /management/p/<projectId>/setCollectedDatum with body: {"id":"email","label":"Adresse e-mail","purpose":"Pour envoyer les liens de connexion","lang":"fr"} [HTTP 201 created]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['datum' => ['id' => 'email', 'label' => 'Adresse e-mail', 'purpose' => 'Pour envoyer les liens de connexion', 'lang' => 'fr']],
            'note' => '201 created: The id was new: the same data as the 200.'
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.invalid' => 'The id is not a slug: letters, numbers, hyphens and underscores only.',
            '400.validation.required' => 'id or label is missing.',
            '400.validation.invalid_type' => 'purpose is neither a string nor a number. Nothing was written, and the purpose kept stays.',
            '400.validation.unsupported_language' => 'lang is not one of the project\'s languages; errors[0].allowed lists what it takes. Nothing was written.',
            '400.validation.invalid_format' => 'The label or the purpose clashes with the shape of a words file (a word where a group of words is, or a group where a word is), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, and errors[] and data.collisions name each clash. Nothing was written: the registry and every words file are as they were.',
            '500.server.file_write_failed' => 'A words file could not be written (500 server.internal_error when the words could not be encoded). What the command had written is put back.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Answers 201 created when the id is new, and 200 success on an update. Drives the /admin/privacy collected-data editor.'
    ],
    'deleteCollectedDatum' => [
        'description' => 'Remove a "data collected" entry. Nulls any atom mappings that pointed at it and clears its label/purpose keys from translate/.',
        'method' => $__help_methods['deleteCollectedDatum'],
        'parameters' => [
            'id' => ['required' => true, 'type' => 'string', 'description' => 'The id of the collected datum to remove (getPrivacyStatus gives them).']
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteCollectedDatum with body: {"id":"email"} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['id' => 'email']
        ],
        'error_responses' => [
            '404.privacy.not_found' => 'No collected datum with this id',
            '400.validation.required' => 'A collected-data id is required.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.'
        ],
        'notes' => 'Mappings that referenced it become unset (null), not deleted.'
    ],
    'setPrivacyMapping' => [
        'description' => 'Map a scanned atom (endpoint, field) to a collected datum, or unset it. The atom comes from the API request-schema scan (getPrivacyStatus); the datum must already exist (setCollectedDatum). The recipient (your server vs a third party) is derived from the endpoint host classification, never stored on the mapping.',
        'method' => $__help_methods['setPrivacyMapping'],
        'parameters' => [
            'endpoint' => ['required' => true, 'type' => 'string', 'description' => 'Atom endpoint key, "apiId/endpointId".'],
            'field' => ['required' => true, 'type' => 'string', 'description' => 'Field name sent by that endpoint.'],
            'datum' => ['required' => false, 'type' => 'string', 'description' => 'Collected-data id; empty / "__unset__" clears the mapping.']
        ],
        'example_post' => 'POST /management/p/<projectId>/setPrivacyMapping with body: {"endpoint":"test-api-auth/login","field":"login","datum":"email"} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['endpoint' => 'test-api-auth/login', 'field' => 'login', 'datum' => 'email']
        ],
        'error_responses' => [
            '400.privacy.unknown_datum' => 'datum is not a declared collected-data id',
            '400.validation.required' => 'Missing endpoint or field',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Drives the /admin/privacy atom-mapping UI. Mapping an atom reduces the unmapped-coverage count.'
    ],
    'setPrivacyHost' => [
        'description' => 'Declare a server the site names, once: a server you operate ("self"), a third party, or the site itself under another of its names ("site"). One declaration covers every address on that server: an API\'s base address, what a page loads from it, a link to it. A third party carries an optional name (a word of the site, each language its own) and privacy-policy URL, both shown wherever the privacy page names it; a server you operate may keep its logs for its own time (retention), else as long as the site\'s. The declaration is the author\'s (QuickSite cannot derive it). Reduces the unclassified-hosts coverage count.',
        'method' => $__help_methods['setPrivacyHost'],
        'parameters' => [
            'host' => ['required' => true, 'type' => 'string', 'description' => 'The server: its name (from getPrivacyStatus.hosts), or any address on it, whose server is taken.', 'validation' => 'A server\'s name (letters, digits, dots and hyphens, an optional port) or an absolute address (http://, https:// or //); kept in lower case', 'example' => 'hooks.x.com'],
            'kind' => ['required' => true, 'type' => 'string', 'enum' => ['site', 'self', 'third-party', 'none'], 'description' => 'Who runs this server: self for a server you operate, third-party for anyone else, site for the site itself reached under this name (an address on it is then internal, as a relative one is). none, or a JSON null, forgets the declaration.'],
            'name' => ['required' => false, 'type' => 'string', 'description' => 'A third party\'s name as the pages show it: a word of the site, written in lang or, without lang, in every language. Without lang it is also the name the registry keeps, the text a language with no word of its own is given when the privacy page is generated; with lang, the registry keeps the name it held (this one when it held none). With no name, the page shows the server by its own name. Ignored for another kind.', 'example' => 'X'],
            'lang' => ['required' => false, 'type' => 'string', 'description' => 'The language name is written in. Left out, every language.', 'validation' => 'One of the project\'s languages (getLangList returns them)', 'example' => 'fr'],
            'privacyUrl' => ['required' => false, 'type' => 'string', 'description' => 'A third party\'s privacy-policy URL: the privacy page links it, in a new tab when it leaves the site. Ignored for another kind.', 'example' => 'https://x.com/privacy'],
            'retention' => ['required' => false, 'type' => 'string', 'description' => 'A server you operate only (kind self): how long it keeps its logs, when not as long as the site\'s (setPrivacyLogs); the privacy page\'s classic sentences then give it its own length. Left out or empty, its logs are kept as long as the site\'s. Ignored for another kind.', 'validation' => 'A duration: a whole number from 1 to 9999 followed by a unit, d (days), w (weeks), mo (months) or y (years)', 'example' => '6mo']
        ],
        'example_post' => 'POST /management/p/<projectId>/setPrivacyHost with body: {"host":"hooks.x.com","kind":"third-party","name":"X","privacyUrl":"https://x.com/privacy"} [HTTP 200 success] or {"host":"media.example.com","kind":"self","retention":"6mo"} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['host' => ['host' => 'hooks.x.com', 'kind' => 'third-party', 'name' => 'X', 'privacyUrl' => 'https://x.com/privacy']]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.invalid' => 'kind must be site, self, third-party or none; or host names no server (a relative address is the site\'s own and takes no declaration); or retention is not a duration. errors[0] names the field. Nothing was written.',
            '400.validation.required' => 'Missing host',
            '400.validation.invalid_type' => 'name or privacyUrl is neither a string nor a number: errors[0].field names it. Nothing was written, and what was declared stays.',
            '400.validation.unsupported_language' => 'lang is not one of the project\'s languages; errors[0].allowed lists what it takes. Nothing was written.',
            '400.validation.invalid_format' => 'The name clashes with the shape of a words file (a word where a group of words is, or a group where a word is), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, and errors[] and data.collisions name each clash. Nothing was written: the registry and every words file are as they were.',
            '500.server.file_write_failed' => 'A words file could not be written (500 server.internal_error when the words could not be encoded). What the command had written is put back.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Drives the /admin/privacy list of outside servers. A declaration replaces the server\'s whole declaration: name and privacyUrl are kept for a third party alone, retention for a server you operate alone, and one left out is no longer held (a name\'s words stay in the words files). host answers the declaration as held, retention for a server you operate when it has one. A forgotten declaration answers host.kind null, whether the server had one or not. getPrivacyStatus answers a third party\'s name as each language\'s pages show it (hosts[].names). A server declared site is one of the site\'s own for every reader of where an address leads: listSiteSources answers its addresses as internal and names it in siteHosts, and the visual editor\'s notice of outside pictures leaves them out. The registry (data/privacy.json, hosts) holds one entry per server, under its name: https://hooks.x.com/a and //HOOKS.X.COM/b are the same server, hooks.x.com and api.x.com two. An entry written under a whole address is read as its server.'
    ],
    'setPrivacyOperator' => [
        'description' => 'Say who runs the site, for the privacy page: its section Who runs this site (the name, whether a person or an organisation runs it, the contact, the link to the site\'s notice) and the contact its section Your rights gives. Each field is optional, and at least one is given: a field given replaces what is held, and an empty text clears it (noticeLabel has its own rule). Nothing is written into a page: the privacy page shows it once generated again.',
        'method' => $__help_methods['setPrivacyOperator'],
        'parameters' => [
            'name' => ['required' => false, 'type' => 'string', 'description' => 'The person or the organisation running the site, as the page shows it in every language. With none, the page has no section Who runs this site (a contact still shows under Your rights).', 'validation' => 'One line, no control character, at most 200 characters; an empty text clears it', 'example' => 'Example Studio'],
            'kind' => ['required' => false, 'type' => 'string', 'enum' => ['natural', 'legal'], 'description' => 'natural for a person, legal for an organisation (a company, an association): the page says which after the name. A JSON null, or an empty text, says neither.'],
            'contact' => ['required' => false, 'type' => 'string', 'description' => 'An e-mail address: the page links it (mailto:) under Who runs this site and under Your rights.', 'validation' => 'An e-mail address, at most 200 characters; an empty text clears it', 'example' => 'contact@example.com'],
            'noticeUrl' => ['required' => false, 'type' => 'string', 'description' => 'Where the site\'s notice is: the page saying who publishes the site (an imprint). The section Who runs this site links it, in a new tab when it leaves the site. Its server, when it names one, is listed by getPrivacyStatus with notice true, and is among the undeclared servers until it is declared (setPrivacyHost).', 'validation' => 'An http(s) address, or an address of the site starting with a single /; at most 200 characters; an empty text clears it', 'example' => 'https://example.com/notice'],
            'noticeLabel' => ['required' => false, 'type' => 'string', 'description' => 'The notice link\'s words, a word of the site. A text is written in lang or, without lang, in every language, and the page then reads the author\'s words: a language with none of its own is given the default text when the page is generated. Empty with lang, while the author\'s words are in use: that language is written the default text at once. Empty without lang: the author\'s words are given up in every language; the page keeps them until it is generated again, and then reads the default; no word is deleted. The default is "<name>\'s website" in each language, <name> being the name the notice\'s server is declared under as a third party (setPrivacyHost), else the server itself; "this site" for a notice inside the site or on a server declared site.', 'validation' => 'One line, no control character, at most 200 characters', 'example' => 'Example Studio'],
            'lang' => ['required' => false, 'type' => 'string', 'description' => 'The language noticeLabel is written in. Left out, every language.', 'validation' => 'One of the project\'s languages (getLangList returns them)', 'example' => 'fr']
        ],
        'example_post' => 'POST /management/p/<projectId>/setPrivacyOperator with body: {"name":"Example Studio","kind":"legal","contact":"contact@example.com"} [HTTP 200 success] or {"noticeUrl":"https://example.com/notice","noticeLabel":"Example Studio","lang":"en"} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['operator' => ['name' => 'Example Studio', 'contact' => 'contact@example.com', 'noticeUrl' => '', 'kind' => 'legal', 'ownNoticeWords' => false]]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.required' => 'None of name, kind, contact, noticeUrl and noticeLabel is given. Nothing was written.',
            '400.validation.invalid' => 'A field is refused: a text over one line, with a control character or over 200 characters; a contact that is not an e-mail address; a noticeUrl that is neither an http(s) address nor an address of the site; a kind other than natural, legal or null (errors[0].expected lists them). errors[0] names the field. Nothing was written.',
            '400.validation.unsupported_language' => 'lang is not one of the project\'s languages; errors[0].allowed lists what it takes. Nothing was written.',
            '400.validation.invalid_format' => 'noticeLabel clashes with the shape of a words file (a word where a group of words is, or a group where a word is), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, and errors[] and data.collisions name each clash. Nothing was written: the registry and every words file are as they were.',
            '500.server.file_write_failed' => 'A words file could not be written (500 server.internal_error when the words could not be encoded). What the command had written is put back.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Kept in data/privacy.json (operator); operator answers name, contact, noticeUrl (\'\' when unset), kind (null when unset) and ownNoticeWords, true while the notice link reads the author\'s words. The notice link\'s words are a word of the site, each language its own: getPrivacyStatus answers them per language (operator.noticeLabel), and they are reworded as any word of the site is. lang is read only with noticeLabel. Drives the /admin/privacy section on who runs the site.'
    ],
    'setPrivacyLogs' => [
        'description' => 'Choose what the privacy page says the site\'s servers keep: QuickSite\'s classic sentences, the author\'s own text, or nothing. There is no default: until the author chooses, the page has no section What our servers keep. Nothing is written into a page: the privacy page shows it once generated again.',
        'method' => $__help_methods['setPrivacyLogs'],
        'parameters' => [
            'mode' => ['required' => true, 'type' => 'string', 'enum' => ['classic', 'custom', 'none'], 'description' => 'classic: the classic sentences. Like any web server, the site\'s keep technical access logs, with the visitor\'s IP address, for retention; they cover the servers declared self (setPrivacyHost) that the pages load from, each with its own retention when it has one; the logs are kept only to keep the site secure and working (the site\'s legitimate interest) and shared with no one. The sentences state those things for the author: a site on a hosting company\'s server, whose logs that company keeps, writes its own text instead. Each sentence is a word of the site the author may reword. custom: the author\'s own text (text). none: no section.', 'example' => 'classic'],
            'retention' => ['required' => 'conditional', 'type' => 'string', 'description' => 'With classic, and needed by it: how long the logs are kept. Ignored with another mode.', 'validation' => 'A duration: a whole number from 1 to 9999 followed by a unit, d (days), w (weeks), mo (months) or y (years)', 'example' => '30d'],
            'text' => ['required' => 'conditional', 'type' => 'string', 'description' => 'With custom: the author\'s own text, a word of the site written in lang or, without lang, in every language. Needed until a language holds one; left out, the text each language holds stays. Ignored with another mode.', 'validation' => 'At most 2000 characters', 'example' => 'Our hosting company keeps access logs, with your IP address, for 30 days.'],
            'lang' => ['required' => false, 'type' => 'string', 'description' => 'The language text is written in. Left out, every language.', 'validation' => 'One of the project\'s languages (getLangList returns them)', 'example' => 'fr']
        ],
        'example_post' => 'POST /management/p/<projectId>/setPrivacyLogs with body: {"mode":"classic","retention":"30d"} [HTTP 200 success] or {"mode":"custom","text":"Our hosting company keeps access logs, with your IP address, for 30 days.","lang":"en"} [HTTP 200 success] or {"mode":"none"} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => ['logs' => ['mode' => 'classic', 'retention' => '30d']]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.validation.invalid' => 'mode is not classic, custom or none (errors[0].expected lists them); classic with no retention (reason missing) or with one that is not a duration; or text is not a text, or is over 2000 characters. errors[0] names the field. Nothing was written.',
            '400.validation.invalid_type' => 'retention is not a string, whatever the mode. Nothing was written.',
            '400.validation.required' => 'custom with no text while no language holds one yet. Nothing was written.',
            '400.validation.unsupported_language' => 'lang is not one of the project\'s languages; errors[0].allowed lists what it takes. Nothing was written.',
            '400.validation.invalid_format' => 'The text clashes with the shape of a words file (a word where a group of words is, or a group where a word is), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, and errors[] and data.collisions name each clash. Nothing was written: the registry and every words file are as they were.',
            '500.server.file_write_failed' => 'A words file could not be written (500 server.internal_error when the words could not be encoded). What the command had written is put back.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Kept in data/privacy.json (logs): classic with its retention; custom with the classic retention it was chosen over, if any, which getPrivacyStatus answers (logs.retention) and its preview of the classic sentences uses, so it can be offered again (classic itself always takes a retention); nothing for none. The custom text is a word of the site, each language its own. logs answers mode and its retention when it holds one; none answers mode null. The custom text each language holds is kept when another mode is chosen, for a later custom. getPrivacyStatus answers the choice (logs, with each language\'s custom text) and the classic sentences in full as the page would write them (logsPreview). Drives the /admin/privacy section on what the servers keep.'
    ],
    'setPrivacyAuthority' => [
        'description' => 'Choose the supervisory authority the privacy page names as the one a visitor can complain to, from the list QuickSite ships and the operator extends, or none. No authority is chosen until the author chooses one: no entry is a default. Nothing is written into a page: the privacy page names it once generated again.',
        'method' => $__help_methods['setPrivacyAuthority'],
        'parameters' => [
            'authority' => ['required' => true, 'type' => 'string', 'description' => 'An id of the list (getPrivacyStatus\'s authorities gives them; a shipped entry\'s id is its country\'s two-letter code in lower case), or "none" (a JSON null or an empty text alike) for no authority.', 'example' => 'be']
        ],
        'example_post' => 'POST /management/p/<projectId>/setPrivacyAuthority with body: {"authority":"be"} [HTTP 200 success] or {"authority":"none"} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => [
                'authority' => 'be',
                'entry' => [
                    'official' => 'Autorité de la protection des données - Gegevensbeschermingsautoriteit (APD-GBA)',
                    'name' => ['en' => 'the Data Protection Authority', 'fr' => 'l\'Autorité de protection des données'],
                    'url' => ['en' => 'https://www.dataprotectionauthority.be', 'fr' => 'https://www.autoriteprotectiondonnees.be'],
                    'note' => null,
                    'unverified' => false
                ]
            ]
        ],
        'error_responses' => [
            '400.validation.required' => 'authority is missing. Nothing was written.',
            '400.validation.invalid' => 'authority is not an id of the list; errors[0].expected lists the ids and none. Nothing was written.',
            '413.validation.size_limit_exceeded' => 'The privacy registry would pass the size cap for project settings files (max_file_bytes.settings in <secure>/management/config/quota.php). Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes the registry larger. Nothing was written.'
        ],
        'notes' => 'The list is <secure>/management/config/supervisory-authorities.json.example, shipped: the data protection authorities of the European Economic Area, one per country. The operator\'s own <secure>/management/config/supervisory-authorities.json beside it adds entries, or replaces a shipped one, by id. No command writes either file. An entry holds, in English at least, the authority\'s name as it reads in a sentence, the phrase that ends "You can also complain" and an https address, in French too where it has them (another language reads English); an entry that lacks one of the three is left out of the list, the reason written to the error log. entry answers the chosen one: its official name, its name and address per language, its note per language (null when it has none), and unverified, true when its name and address are the European Data Protection Board\'s alone, not confirmed on the authority\'s own site. none answers authority null and no entry. Kept in data/privacy.json (authority). When the page is generated again it writes the authority\'s name, phrase and address as words of the site where the site has none (each the author\'s to reword), names it under Your rights with its address in the page\'s language, and lists it among the links to other sites. Drives the /admin/privacy section on the supervisory authority.'
    ],
    'generatePrivacyPolicy' => [
        'description' => 'Write the privacy page\'s blocks at an author-chosen route, deterministically from the privacy registry\'s settings, the site\'s sources (listSiteSources), the API scan and what the site keeps in the browser. Each block is one node the generator marks as its own (a generatedBy key on the node, which nothing draws), written only when it has something to say: the title and the intro; who runs the site (setPrivacyOperator); what the servers keep (setPrivacyLogs); the data collected; the data shared with third parties; the third-party sign-in; what the site keeps in the browser; content loaded from other sites before any click; links to other sites; the visitor\'s rights, with the chosen supervisory authority (setPrivacyAuthority). On a page that exists, only the blocks change, and every other node on it is the author\'s and stays. Records the route in data/privacy.json with what was written, so getPrivacyStatus can say when the page no longer matches the settings. Seeds the words the blocks show in every language the pages read, only where a key has no text, so an edited text is never replaced: the keys the blocks name (their words from <secure>/src/translations/<lang>.json; a language with no file there takes English\'s), the page\'s title (page.titles.<route>) from the policy\'s own title word, and the words a value of the page makes (a duration, a count, a third party\'s name, the notice link\'s words, the chosen authority\'s name, phrase and address); no word the page does not show. The labels and purposes of collected data are the author\'s, and are not seeded. It never refuses for an outside server nobody declared: the page does not mention it, and undeclaredHosts names it.',
        'method' => $__help_methods['generatePrivacyPolicy'],
        'parameters' => [
            'route' => ['required' => true, 'type' => 'string', 'description' => 'Route to host the page (1-5 lowercase literal segments). A route that does not exist is created, its missing parents with it. On a route that exists, a page that holds this page\'s blocks is written again with no confirmation; a page that holds none of them (an empty page included), and a rebuild, need overwrite, else the command answers 409.', 'example' => 'privacy'],
            'overwrite' => ['required' => false, 'type' => 'boolean', 'description' => 'Accept that the page at a route that exists changes: needed when it holds none of this page\'s blocks yet (they are added to it; an empty page is written whole), and with rebuild. Without it the command refuses rather than touch the page, so the caller can re-send with overwrite:true once it knows.', 'example' => 'true', 'default' => false],
            'rebuild' => ['required' => false, 'type' => 'boolean', 'description' => 'Write the whole page anew, as on a new route: one main element holding the blocks, every node of the author\'s on the page dropped. On a route that exists it needs overwrite. For a page an older generation wrote whole (olderPage), or to start again.', 'example' => 'true', 'default' => false]
        ],
        'example_post' => 'POST /management/p/<projectId>/generatePrivacyPolicy with body: {"route":"privacy"} [HTTP 200 success] or {"route":"privacy","overwrite":true} [HTTP 200 success]',
        'success_response' => [
            'status' => 200,
            'code' => 'success',
            'data' => [
                'translationsRemoved' => [],
                'route' => '/privacy',
                'overwritten' => false,
                'rebuilt' => false,
                'blocks' => ['title' => 'written', 'intro' => 'written', 'who' => 'written', 'logs' => 'written', 'collect' => 'written', 'sharing' => 'written', 'oauth' => 'absent', 'storage' => 'written', 'embeds' => 'absent', 'links' => 'written', 'rights' => 'written'],
                'collected' => 3,
                'thirdParties' => 1,
                'undeclaredHosts' => '[host] (the outside servers the site names that no declaration covers: the page does not mention them)',
                'languagesSeeded' => '{lang: keysAdded} (the page\'s title counts as one key)',
                'languagesFailed' => '["fr"] (present only when a translation file could not be written; the page is written)',
                'olderPage' => 'true (present only when the page holds none of this page\'s blocks but carries its classes, as a page an older generation wrote whole)'
            ]
        ],
        'error_responses' => [
            '500.server.file_read_failed' => 'A sign-in route takes its provider from the address and data/oauth-secrets.json could not be read. No page was written (server.data_folder_closed where the server can name the closed folder).',
            '500.server.invalid_json' => 'A sign-in route takes its provider from the address and data/oauth-secrets.json holds no JSON object. No page was written.',
            '409.api.error.conflict' => 'The route does not exist, and an alias has its address, or that of a parent the call would make: it would hide the page. data holds route and alias. Nothing was written. Delete the alias first (deleteAlias), or choose another route.',
            '409.route.exists' => 'The route exists, overwrite is not true, and either its page holds none of this page\'s blocks (an empty page included) or rebuild is asked: re-send with overwrite:true. data holds route, exists, needsConfirm and rebuild (what the confirmation accepts: the blocks added to the page, or the page rebuilt). Nothing was written.',
            '400.validation.invalid_type' => 'overwrite or rebuild says neither yes nor no: errors[0].field names it. Nothing was written.',
            '400.route.invalid' => 'Route must have 1-5 segments',
            '400.route.invalid_segment' => 'Invalid route segment',
            '400.validation.required' => 'A route is required for the privacy-policy page.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy-policy page structure.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A block about to be written holds an attribute the write gate refuses (a value the author set elsewhere, such as a third party\'s privacy link or the notice\'s address): a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'translationsRemoved lists the unchanged starting words removed after the policy blocks changed, by translation file name without its extension. An unreadable source prevents removal. The page is written from the settings and from what QuickSite can see of the site: it is not legal advice, and a script the author wrote, an embedded service or the server\'s own logs may do what no setting says. Read it, and check it covers the site. THE BLOCKS, in the page\'s order, each a section (classes qs-privacy-policy__section and qs-privacy-policy__<id>) but the title (a heading) and the intro (a paragraph), each written only when it has something to say: who, when a name is set (setPrivacyOperator): the name and the kind of person running the site when kind says it, the contact (a mailto: link) when one is set, the notice link when noticeUrl is set; logs, once the author chose the classic sentences (with a retention) or wrote their own text (setPrivacyLogs): there is no default; collect, when a collected datum is declared: a table of each label and purpose; sharing, when an API sends a mapped field to a server declared third-party: each such third party, the data it receives and its privacy link; oauth, when the project\'s sign-in routes offer a provider: the providers, as generateCookiePolicy lists them; storage, when the site keeps something in a visitor\'s browser (the storage registry\'s keys and listStorageItems\' builtIn) and cookieSection is not omit: how many cookies and other entries, and a link to the cookie page when it exists; embeds, when a server declared third-party is asked for something before any click: on load, or when a video or a sound is played; links, when the pages (the notice link included) link to a server declared third-party that is asked for nothing before a click, or an authority is chosen: their names, and whether every such link opens in a new tab; rights, when a contact is set or an authority chosen: the visitor\'s rights, the contact to write to, and the authority with its address in the page\'s language. The classic sentences cover the servers declared self that the pages load from, each with its own retention when it has one (setPrivacyHost). A server declared site is the site\'s own, and one nobody declared is not mentioned (undeclaredHosts names them). A link leaving the site opens in a new tab and says so. What the two policy generators wrote on their pages is not read as the site\'s sources, so a generation run twice writes the same page. A generation on a page that exists changes the blocks alone, as generateCookiePolicy\'s does (each block found replaced where it stands with its own class kept, one with nothing to say removed, a missing one inserted beside its neighbours, a copy kept as the author\'s, the page class qs-privacy-policy-page added to the first top-level main element when missing, every other node kept); the note an older generation closed the page with is removed. blocks, overwritten, rebuilt, olderPage and the 409 are as generateCookiePolicy\'s. collected counts the collected data, thirdParties the third parties in the sharing section. Words resolve live (textKeys): a reworded word needs no generation, a changed setting does (getPrivacyStatus\'s stale says when the page no longer matches). Drives the /admin/privacy Generate/Update flow.'
    ],
    'deletePrivacyPolicy' => [
        'description' => 'Delete the generated privacy-policy page (the route recorded in data/privacy.json): its blocks are taken out, and the route and its page go when nothing of the author\'s is left on it; a page holding the author\'s own parts beside the blocks (a page the blocks were added to) keeps them, and its route. The recorded route is cleared either way. No body — the route is read from privacy.json so an unrelated route cannot be deleted by accident. Parent routes stay.',
        'method' => $__help_methods['deletePrivacyPolicy'],
        'parameters' => [],
        'example_delete' => 'DELETE /management/p/<projectId>/deletePrivacyPolicy [HTTP 200 success]',
        'success_response' => ['status' => 200, 'code' => 'success', 'data' => ['translationsRemoved' => [], 'route' => '/privacy', 'routeDeleted' => true, 'pageKept' => false]],
        'error_responses' => ['400.privacy.no_policy_route' => 'No privacy-policy route is configured for this project.',
            '500.server.operation_failed' => 'The page kept could not be written without the blocks.'],
        'notes' => 'translationsRemoved lists the unchanged starting words removed after the policy blocks changed, by translation file name without its extension. An unreadable source prevents removal. Nothing of the author\'s is left when the page holds no text, no placed component and no element but empty wrappers (main, div, section, article, header, footer, aside, nav); a node copied from a block counts as the author\'s. routeDeleted is true when the route and its page files went; pageKept when the page stays without the blocks, and its route with it (getPrivacyStatus\'s pageOwnParts says which beforehand); both are false when the route was already gone (stale reference cleared). It only removes content, so neither the size cap nor the storage quota refuses it.'
    ],
    'setPrivacyCookieSection' => [
        'description' => 'Set whether the generated privacy page has its section What this site keeps in your browser: "auto" (written when the site keeps something in a visitor\'s browser, with a link to the cookie page when it exists) or "omit" (left out, for a site that says it elsewhere).',
        'method' => $__help_methods['setPrivacyCookieSection'],
        'parameters' => [
            'cookieSection' => ['required' => true, 'type' => 'string', 'enum' => ['auto', 'omit'], 'description' => 'auto writes the section when the site keeps something in the browser (the storage registry\'s keys, or what QuickSite itself keeps: listStorageItems\' builtIn); omit leaves it out.']
        ],
        'example_post' => 'POST /management/p/<projectId>/setPrivacyCookieSection with body: {"cookieSection":"omit"} [HTTP 200 success]',
        'success_response' => ['status' => 200, 'code' => 'success', 'data' => ['cookieSection' => 'omit']],
        'error_responses' => ['400.validation.invalid' => 'cookieSection must be auto or omit',
            '413.validation.size_limit_exceeded' => 'The privacy registry would pass the size cap for project settings files (max_file_bytes.settings in <secure>/management/config/quota.php). Nothing was written.',
            '500.server.operation_failed' => 'Failed to write the privacy registry.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes the registry larger. Nothing was written.'],
        'notes' => 'Applies when the privacy page is generated again (getPrivacyStatus\'s stale says when the page no longer matches). Drives the /admin/privacy box that leaves the section out.'
    ],

    'getApiEndpoint' => [
        'description' => 'Gets a single endpoint by ID, including the parent API\'s auth configuration.',
        'method' => $__help_methods['getApiEndpoint'],
        'path_parameters' => ['apiId' => 'segments', 'endpointId' => 'segments'],
        'parameters' => [
            'endpointId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'The endpoint ID to retrieve (URL segment)',
                'example' => 'contact-submit'
            ],
            'apiId' => [
                'required' => false,
                'type' => 'string',
                'description' => 'API filter for faster lookup or when duplicate IDs exist (URL segment)',
                'example' => 'main-backend'
            ]
        ],
        'example_get' => 'GET /management/p/<projectId>/getApiEndpoint/contact-submit [HTTP 200 operation.success] or GET /management/p/<projectId>/getApiEndpoint/main-backend/contact-submit [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Endpoint retrieved successfully',
            'data' => [
                'endpoint' => [
                    'id' => 'contact-submit',
                    'name' => 'Submit Contact Form',
                    'path' => '/contact',
                    'method' => 'POST',
                    'requestSchema' => [
                        'type' => 'object',
                        'required' => ['name', 'email'],
                        'properties' => [
                            'name' => [
                                'type' => 'string'
                            ],
                            'email' => [
                                'type' => 'string',
                                'format' => 'email'
                            ]
                        ]
                    ],
                    'apiId' => 'main-backend',
                    'apiName' => 'Main Backend',
                    'baseUrl' => 'https://api.example.com',
                    'fullUrl' => 'https://api.example.com/contact',
                    'apiAuth' => [
                        'type' => 'bearer',
                        'tokenSource' => 'localStorage:apiToken'
                    ]
                ],
                'keys' => [
                    'needed' => false,
                    'origin' => 'https://api.example.com',
                    'why' => null,
                    'preview' => ['saved' => false, 'origin' => null, 'sent' => false],
                    'build' => ['saved' => false, 'origin' => null, 'sent' => false]
                ],
                'hasDuplicates' => false,
                'duplicateCount' => 1
            ]
        ],
        'error_responses' => [
            '400.api.error.missing_parameter' => 'Missing endpoint ID',
            '400.api.error.invalid_parameter' => 'apiId is no text',
            '404.api.error.not_found' => 'Endpoint not found'
        ],
        'notes' => 'If the same endpoint ID exists in multiple APIs and apiId is not specified, returns the first match. Check hasDuplicates in response to handle ambiguity. keys says of the endpoint\'s API whether its keys are saved and for which server, never a key, as listApiEndpoints does. keys_unreadable too, when the project\'s file of keys cannot be read.'
    ],
    
    'addApi' => [
        'description' => 'Creates a new API group for organizing external endpoints. Endpoints are added via editApi.',
        'method' => $__help_methods['addApi'],
        'parameters' => [
            'apiId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Unique identifier for the API (alphanumeric, dashes, underscores)',
                'example' => 'main-backend'
            ],
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Human-readable display name',
                'example' => 'Main Backend API'
            ],
            'baseUrl' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Base URL for all endpoints in this API',
                'example' => 'https://api.example.com'
            ],
            'description' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Optional description of the API',
                'example' => 'Our primary REST API'
            ],
            'auth' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Authentication configuration: {type: "none"|"bearer"|"apiKey"|"basic"|"cookie", tokenSource}. Only the keys a runtime reads are kept (type, tokenSource, csrf with its from and to, refreshEndpoint, refreshTokenSource, refreshTokenBodyField, responseTokenPath, responseRefreshTokenPath): an auth object names where a credential is kept, never the credential, and it is written into the page script every visitor reads. A bearer or basic token is read in the browser from a storage key: tokenSource "localStorage:key" or "sessionStorage:key". An API key is sent by the server in a request header: tokenSource "header:Header-Name", where the name is an RFC 7230 token: letters, digits and ! # $ % & \' * + - . ^ _ ` | ~. Types none and cookie take no tokenSource. Any other pair is refused: nothing reads it.',
                'example' => '{"type": "bearer", "tokenSource": "localStorage:apiToken"}'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/addApi with body: {"apiId": "main-backend", "name": "Main Backend", "baseUrl": "https://api.example.com", "auth": {"type": "bearer", "tokenSource": "localStorage:apiToken"}} [HTTP 201 operation.success]',
        'success_response' => [
            'status' => 201,
            'code' => 'operation.success',
            'message' => "API 'main-backend' created successfully",
            'data' => [
                'apiId' => 'main-backend',
                'api' => [
                    'name' => 'Main Backend',
                    'description' => '',
                    'baseUrl' => 'https://api.example.com',
                    'auth' => [
                        'type' => 'bearer',
                        'tokenSource' => 'localStorage:apiToken'
                    ],
                    'endpoints' => [],
                    'created' => '2026-01-15 10:30:00'
                ]
            ]
        ],
        'error_responses' => [
            '400.api.error.missing_parameter' => 'Missing required parameter (apiId, name, or baseUrl)',
            '400.api.error.invalid_parameter' => 'API with this ID already exists, or an invalid apiId, baseUrl or auth (a tokenSource its auth type does not read, a header name that is not an RFC 7230 token, and a CSRF cookie whose name starts with qs_ or qsp_, in any letter case, a QuickSite cookie, included); the message says which',
            '500.server.file_write_failed' => 'The registry could not be saved. Nothing was added.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'After creating an API, add endpoints using editApi with addEndpoint parameter. The API config is stored in data/api-endpoints.json and compiled to qs-api-config.js for client-side use.'
    ],
    
    'editApi' => [
        'description' => 'Modifies an existing API group or manages its endpoints. Can update API properties, add/edit/delete individual endpoints, or replace all endpoints.',
        'method' => $__help_methods['editApi'],
        'parameters' => [
            'apiId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'API to edit',
                'example' => 'main-backend'
            ],
            'name' => [
                'required' => false,
                'type' => 'string',
                'description' => 'New display name',
                'example' => 'Updated API Name'
            ],
            'baseUrl' => [
                'required' => false,
                'type' => 'string',
                'description' => 'New base URL',
                'example' => 'https://new-api.example.com'
            ],
            'description' => [
                'required' => false,
                'type' => 'string',
                'description' => 'New description',
                'example' => 'Updated description'
            ],
            'auth' => [
                'required' => false,
                'type' => 'object',
                'description' => 'New authentication config, in the shape addApi takes, the same keys kept. A bearer or basic token is read in the browser from a storage key: tokenSource "localStorage:key" or "sessionStorage:key". An API key is sent by the server in a request header: tokenSource "header:Header-Name", where the name is an RFC 7230 token: letters, digits and ! # $ % & \' * + - . ^ _ ` | ~. Types none and cookie take no tokenSource. Any other pair is refused: nothing reads it.',
                'example' => '{"type": "apiKey", "tokenSource": "header:X-API-Key"}'
            ],
            'endpoints' => [
                'required' => false,
                'type' => 'array',
                'description' => 'Full replacement of all endpoints (use with caution). Each is checked as addEndpoint checks it, and one refused changes nothing. An endpoint the list leaves out goes as deleteEndpoint removes one, with what refers to it.',
                'example' => '[{"id": "ep1", "name": "Endpoint 1", "path": "/ep1", "method": "GET"}]'
            ],
            'addEndpoint' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Add a single endpoint: {id, name, path, method, description?, auth?, requestSchema?, responseSchema?, headers?, queryParams?, responseBindings?, callableFrom?}. The id cannot be "0". path starts with / and holds only letters, digits, - . _ ~ ! $ & \' ( ) * + , ; = : @ / ? and %XX escapes (":name" segments are placeholders). method: GET, POST, PUT, PATCH or DELETE; the server does not call an endpoint that holds another one, by import or by hand. auth: what a call carries, in the browser and on the server alike: absent, "inherit" or "required" the API\'s auth, "none" nothing, or an auth object in the shape addApi takes, the same keys kept. Anything else is refused. headers: a map of header name (an RFC 7230 token) to text with no CR, LF or NUL, sent by the server on a call and on a test; it may not name Host, Content-Length, Transfer-Encoding, Connection, Authorization, Cookie or the header that carries the API\'s key, nor Range on an endpoint called with a key (a part of an answer can hold a part of the key), and is checked again before any request, because a registry can arrive by import or by hand. callableFrom: "client" | "server" | "both". Absent = auto-derived from auth type (apiKey → server; others → both). Server-only endpoints are filtered out of qs-api-config.js. responseBindings: kept as sent, but a binding that writes an attribute in the page (no renderMode, or one other than list, componentList and count) names it as text, and only one an author could write on a page: not an event handler (on followed by letters, in any letter case), not srcdoc, not a name starting data-consent- (in any letter case: the consent banner and popup read those to decide what a click records), and nothing outside letters, digits, underscore, colon and hyphen. The browser holds every binding to the same rule, refuses an iframe\'s src and sandbox and a meta\'s content and http-equiv there, writes # for a URL attribute (href, src, action and the like) whose value names a scheme other than http, https, mailto and tel, and composes a value starting with one / in href, src and the other attributes a written address is composed in as a written one is: the site\'s base and, on a multilingual site, the page\'s language.',
                'example' => '{"id": "contact", "name": "Contact Form", "path": "/contact", "method": "POST"}'
            ],
            'editEndpoint' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Edit existing endpoint: {id: "endpoint-to-edit", updates: {...}}. Updates accept the same fields as addEndpoint, including callableFrom (clear with empty string to revert to auto-derive).',
                'example' => '{"id": "contact", "updates": {"name": "New Name", "path": "/new-path"}}'
            ],
            'deleteEndpoint' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Delete endpoint by ID',
                'example' => 'old-endpoint'
            ],
            'renameEndpoint' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Rename an endpoint id and re-point every reference to it: {from, to, updates?}. Use this rather than deleteEndpoint plus addEndpoint, which would leave references pointing at an id that no longer exists.',
                'example' => '{"from": "contact", "to": "contact-submit"}'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/editApi with body: {"apiId": "main-backend", "addEndpoint": {"id": "users-list", "name": "List Users", "path": "/users", "method": "GET"}} [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => "API 'main-backend' updated successfully",
            'data' => [
                'apiId' => 'main-backend',
                'api' => '{name, description, baseUrl, auth, endpoints, created, updated}',
                'endpointCount' => 3,
                'countKeyWarnings' => [
                    [
                        'api' => 'main-backend',
                        'endpoint' => 'users-list',
                        'slot' => 'many',
                        'key' => 'users.many',
                        'missingIn' => ['fr']
                    ]
                ],
                'enumSync' => [
                    'written' => true,
                    'count' => 0,
                    'warnings' => []
                ],
                'resolverCacheCleared' => 0,
                'keysForAnotherAddress' => []
            ]
        ],
        'error_responses' => [
            '400.api.error.missing_parameter' => 'Missing apiId or no updates provided',
            '400.api.error.invalid_parameter' => 'A field sent in another shape than its own (a list or an object where a text is meant, a text where an object is), endpoint already exists (when adding), invalid update operation, invalid callableFrom value (must be client/server/both or omitted for auto-derive), an endpoint path outside its character set, an invalid endpoint auth or headers map, a tokenSource its auth type does not read, a tokenSource header name that is not an RFC 7230 token, a CSRF cookie whose name starts with qs_ or qsp_ in any letter case (a QuickSite cookie), or a response binding whose attribute a page could not hold (the message names the binding by its place in the list)',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '404.api.error.invalid_parameter' => 'No API or endpoint with this id: a 404 under this code, and the message says which.',
            '500.server.file_write_failed' => 'The registry could not be saved. Nothing was changed.'
        ],
        'notes' => 'Use ONE endpoint operation per request: endpoints (full replace), addEndpoint, editEndpoint, deleteEndpoint or renameEndpoint. **enumSync** says whether qs-enums.js was written again, with what it holds and any binding it could not resolve. **resolverCacheCleared** counts the project\'s cached answers of this API dropped by the edit. **keysForAnotherAddress**: when baseUrl changed, the saved keys of this API (preview, build; build only for someone who may set them) that are for the server it had before. A key goes only to the server it was saved for, so they are kept and not sent to the new one until each is saved again with setApiKey; going back to the first address makes them good again. **cascadeCleanup** (an endpoint removed: pageEventsRemoved, interactionsRemoved, modifiedFiles, refusedFiles) and **cascadeRename** (an endpoint renamed: from, to, pageEventsUpdated, interactionsUpdated, modifiedFiles, refusedFiles) are present only then. A structure file the write check refuses keeps its old reference, is named in refusedFiles, and the message says so. Regenerates qs-api-config.js automatically (server-only endpoints are filtered out). **callableFrom**: per-endpoint marker — "client"/"server"/"both", or absent for auto-derive (apiKey → server, others → both). **countKeyWarnings**: advisory list of count-sentence bindings whose translation key does not resolve in every project language (empty array when all resolve). The edit is saved regardless. **auth.csrf**: optional on auth type "cookie" only — {"from": "cookie:XSRF-TOKEN", "to": "header:X-XSRF-TOKEN"} makes QS.fetch echo the named cookie into the named request header (the double-submit pattern used by the AUTHOR\'s own API, unrelated to QuickSite\'s session). A cookie whose name starts with qs_ or qsp_, in any letter case and behind __Host- or __Secure- too, is one of QuickSite\'s own and refused; the page script ignores one a registry holds. keys_unreadable (closed or not_json, as listApiEndpoints says it) is there when the project\'s file of keys could not be read, so that whether a key was saved for the old address is not known.'
    ],
    
    'deleteApi' => [
        'description' => 'Deletes an API group and all its endpoints. This action cannot be undone.',
        'method' => $__help_methods['deleteApi'],
        'path_parameters' => ['apiId' => 'segments'],
        'parameters' => [
            'apiId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'API to delete (URL segment or body param)',
                'example' => 'old-api'
            ]
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteApi/old-api [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => "API 'old-api' deleted successfully",
            'data' => [
                'apiId' => 'old-api',
                'deletedEndpoints' => 5,
                'keysRemoved' => ['preview'],
                'keysNotRemoved' => false,
                'resolverCacheCleared' => 0,
                'cascadeCleanup' => [
                    'pageEventsRemoved' => 0,
                    'interactionsRemoved' => 0,
                    'modifiedFiles' => [],
                    'refusedFiles' => []
                ]
            ]
        ],
        'error_responses' => [
            '400.api.error.missing_parameter' => 'Missing API ID',
            '404.api.error.invalid_parameter' => 'No API with this id: a 404 under this code.',
            '500.server.file_write_failed' => 'The registry could not be saved. Nothing was removed.'
        ],
        'notes' => 'Removes the API and all its endpoints from api-endpoints.json, then the keys the project saved for it (keysRemoved names the sets, build only for someone who may set them; they cannot be read back) and the answers its pages kept from it. keysNotRemoved is true when the file of keys could not be changed: the message says so, and setApiKey with clear removes them, the API gone or not. When that file cannot be read, keysNotRemoved is null and keys_unreadable says why (closed or not_json, as listApiEndpoints says it): whether a key of this API is still in it is not known. Regenerates qs-api-config.js automatically. Also removes the page-event calls and interactions that refer to the API: a structure file the write check refuses keeps its reference, is named in cascadeCleanup.refusedFiles, and the message says so. Cannot be undone - use backupProject first if needed.'
    ],
    
    'setApiKey' => [
        'description' => 'Saves or removes one of the two keys this project holds for one of its APIs: "preview" (sent by the project\'s pages on this installation) or "build" (carried by a build to the deployed site). A key is saved for the server of the API\'s address and is sent to no other. Writes only the project\'s data/api-keys.json. No answer contains a key: one saved cannot be read back.',
        'method' => $__help_methods['setApiKey'],
        'destructive' => true,
        'parameters' => [
            'apiId' => ['required' => true, 'type' => 'string', 'description' => 'An API of the project\'s registry whose calls carry an API key: its own authentication is one, or an endpoint\'s is (listApiEndpoints says so in keys.needed).', 'example' => 'catalogue'],
            'set' => ['required' => true, 'type' => 'string', 'enum' => ['preview', 'build'], 'description' => '"preview": the key the project\'s pages, and a test of an endpoint, send on this installation. "build": the key a build carries to the deployed site when it is asked to (include_secrets).', 'example' => 'preview'],
            'key' => ['required' => 'conditional', 'type' => 'string', 'description' => 'The key, as the API gives it. Required unless clear is true. 1 to 4096 printable ASCII characters; a space inside is kept, for an API that wants a word before the key (Bearer, Token), none at an end. It is sent as it is, in the header the API\'s authentication names. Send it in the request body, never in the address.'],
            'origin' => ['required' => false, 'type' => 'string', 'description' => 'The address the sender believes the key is for. When the API\'s is on another server, nothing is saved (409): a key saved for the wrong server could not be read back and would be found out late. The admin panel always sends it.', 'example' => 'https://api.example.com'],
            'clear' => ['required' => false, 'type' => 'boolean', 'description' => 'true removes this key. Always taken, also for an API that asks for no key any more, or that is gone and left one.', 'example' => 'false']
        ],
        'example_post' => 'POST /management/p/<projectId>/setApiKey with body: {"apiId":"catalogue","set":"preview","key":"fictional-example-api-key","origin":"https://api.example.com"} (an API of the project at that address, whose authentication is an API key; a fictional key) [HTTP 200 api.key.saved] or {"apiId":"catalogue","set":"preview","clear":true} [HTTP 200 api.key.cleared]',
        'success_response' => [
            'status' => 200,
            'code' => 'api.key.saved',
            'message' => 'The preview key of \'catalogue\' was saved. It is sent to https://api.example.com alone.',
            'data' => ['apiId' => 'catalogue', 'set' => 'preview', 'origin' => 'https://api.example.com', 'key_set' => true, 'resolverCacheCleared' => 0],
            'note' => '200 api.key.cleared: clear was true and the key is removed: data.origin is null and data.key_set false.'
        ],
        'error_responses' => [
            '400.validation.failed' => 'apiId or set missing or invalid; key missing or malformed; origin malformed; key sent in the address; or no key can be saved for this API, errors[0].field being apiId and its reason takes_no_key (no call to it carries one: set its authentication first), address_not_https (a key would travel in clear; plain http is accepted on a development installation) or address_unreadable (its address does not name one server plainly)',
            '404.api.error.not_found' => 'The project has no API with this id; with clear, nor a key saved under it',
            '409.api.key.address_changed' => 'origin is not on the server of the API\'s address. Nothing was saved; data.origin is the API\'s and data.sent the one received',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.invalid_json' => 'The project\'s data/api-keys.json is not a JSON object, so it is not written over',
            '500.server.file_read_failed' => 'The project\'s data/api-keys.json is there and could not be read, so it is not written over (on any system but Windows the code is 500 server.data_folder_closed, and data.folders names the folder)',
            '500.server.file_write_failed' => 'The project\'s data/api-keys.json could not be written',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Answers api.key.cleared when clear is true. THE SERVER: a key is saved with the origin of the API\'s address that day, its scheme, name and port, and is sent only when the finished address of a call is on that origin, whatever the registry says by then: an address changed by editApi, a restore, an import or by hand leaves the key where it is and sends it nowhere, until it is saved again or the address comes back. A subdomain, another port and http beside https are other servers; the path does not count. An address with a name before the host, or written so that two readers could name two servers, takes no key. When a call has no key to send, nothing is sent: see setRouteResolver for what a page then answers, and testApiEndpoint. TWO KEYS: on this installation the preview key alone is read; a build carries the build key alone, and on the deployed server QS_API_<API>_KEY comes first (the API\'s id upper-cased, every run of other characters folded to "_"); the installation itself never reads that variable. THE VARIABLE NAMES ITS SERVER TOO: it holds the address its key is for, a space, then the key, as one value (https://api.example.com the-key). Written otherwise it is not used: nothing is sent, even when the file has a key of its own, and the error log says the form. Set for another server than the one the site\'s file names for this API, it is passed over when the file has a key of its own, and nothing is sent when it has none. So a site built again for another address, or two sites of one server, never send it elsewhere. Saving or removing the preview key drops the answers the project\'s pages kept from the API (resolverCacheCleared), since they came with another key. An answer of the API that repeats the key it received is kept and shown with *** in its place, as it is or as JSON, HTML or an address spells it, for a key of eight characters or more. The keys are in a backup and its restore; an export and a build carry the build keys only when asked (include_secrets), and a clone carries none. deleteApi removes them.'
    ],

    'testApiEndpoint' => [
        'description' => 'Makes a real HTTP request to a registered external API endpoint for testing. Only registered endpoints can be tested - no arbitrary URLs allowed.',
        'method' => $__help_methods['testApiEndpoint'],
        'parameters' => [
            'endpointId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Endpoint to test',
                'example' => 'contact-submit'
            ],
            'apiId' => [
                'required' => false,
                'type' => 'string',
                'description' => 'API filter (required if duplicate endpoint IDs exist)',
                'example' => 'main-backend'
            ],
            'testData' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Request body for POST/PUT/PATCH endpoints. A secret parameter (a sign-in body holds a password): read from the request body alone.',
                'example' => '{"name": "Test User", "email": "test@example.com"}'
            ],
            'queryParams' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Query parameters for GET requests',
                'example' => '{"page": 1, "limit": 10}'
            ],
            'headers' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Additional headers to include. Held to the rule of an endpoint\'s headers (see editApi addEndpoint). A secret parameter (one may carry a key): read from the request body alone, each value shown *** in data.request.headers.',
                'example' => '{"X-Custom-Header": "value"}'
            ],
            'authToken' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The credential of this test alone: text with no CR, LF or NUL. Sent only when a call to this endpoint carries a credential (see editApi addEndpoint, auth). For an endpoint that asks for an API key it takes the place of the project\'s saved preview key, which is sent when this is left out, and goes to one server alone (origin). A secret parameter: read from the request body alone.',
                'example' => 'test-token-123'
            ],
            'origin' => [
                'required' => false,
                'type' => 'string',
                'description' => 'The address an API key typed as authToken is for, http or https. The key goes to that server and to no other: when the test goes elsewhere, nothing is sent (400 api.error.no_key). Left out, it is the API\'s own address; the admin panel sends the one it shows. It has no effect without an authToken, or on an endpoint that asks for no API key.',
                'example' => 'https://api.example.com'
            ],
            'timeout' => [
                'required' => false,
                'type' => 'integer',
                'description' => 'Request timeout in seconds: a whole number from 1 to 60 (default: 30)',
                'example' => 10
            ],
            'pathParams' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Values for the ":placeholder" segments in the endpoint path. Substituted into the URL before any query parameters are appended.',
                'example' => '{"id": "42"}'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/testApiEndpoint with body: {"endpointId": "example-contact-submit", "testData": {"name": "Test", "email": "test@example.com"}} (before registering example-contact-submit) [HTTP 404 api.error.not_found]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'message' => 'Endpoint test successful (HTTP 200)',
            'data' => [
                'endpoint' => [
                    'id' => 'contact-submit',
                    'apiId' => 'main-backend',
                    'name' => 'Submit Contact Form',
                    'method' => 'POST',
                    'url' => 'https://api.example.com/contact'
                ],
                'request' => [
                    'method' => 'POST',
                    'url' => 'https://api.example.com/contact',
                    'headers' => [
                        'Content-Type' => 'application/json',
                        'Authorization' => 'Bearer ***'
                    ],
                    'body' => [
                        'name' => 'Test',
                        'email' => 'test@test.com'
                    ],
                    'key' => '(an endpoint that asks for an API key only) stored | typed'
                ],
                'response' => [
                    'status' => 200,
                    'headers' => [
                        'Content-Type' => 'application/json'
                    ],
                    'body' => [
                        'success' => true,
                        'id' => 123
                    ],
                    'isJson' => true,
                    'bodyLength' => 26
                ],
                'timing' => [
                    'duration_ms' => 245
                ],
                'success' => true
            ],
            'note' => '200 operation.warning: The endpoint answered outside 2xx: the same data, with success false. The test ran.'
        ],
        'error_responses' => [
            '400.api.error.missing_parameter' => 'endpointId is missing.',
            '400.validation.failed' => 'authToken, headers or testData sent in the address: refused before the command runs, errors[0] is {field, reason: in_query_string}, and the value is repeated nowhere.',
            '400.api.error.invalid_parameter' => 'Several APIs hold this endpoint id: specify apiId (data.duplicateApis lists them). Or the endpoint\'s path does not begin with a slash. Or its method, auth or headers, the headers parameter or authToken break the rule a real call is held to, in which case nothing is sent. Or apiId is no text, or queryParams or pathParams is no object. Or timeout is not a whole number from 1 to 60.',
            '400.api.error.no_key' => 'The endpoint asks for an API key, and none can be sent to this address. Nothing was sent. data.reason says why, and the message is the sentence for it. Of the project\'s preview key, when none was typed: missing, left_out, other_origin (it was saved for data.saved_for, and this call goes to data.origin), address_not_https, address_unreadable or unreadable (their file is not a JSON object). Of a key typed as authToken: address_changed (it is for data.saved_for, the server of origin or else of the API\'s address, and this call goes to data.origin), address_not_https (plain http is accepted on a development installation) or address_unreadable. See setApiKey.',
            '404.api.error.not_found' => 'Endpoint not found',
            '400.api.error.blocked_url' => 'Endpoint URL blocked by SSRF policy. data.url names it, and nothing is sent.',
            '500.api.error.internal_error' => 'Error testing endpoint. PHP\'s own text is in the message on a development installation only, and in the error log.',
            '500.server.file_read_failed' => 'The project\'s file of API keys is there and could not be read. Nothing was sent (on any system but Windows the code is 500 server.data_folder_closed, and data.folders names the folder).',
            '403.quota.agent_budget_reached' => 'The caller is an agent that has made every change its person gave it. The source was not asked, and there is no Retry-After (see limits.agent_changes in the overview).',
            '429.quota.rate_limited' => 'A window of the write rate is used up (see limits.write_rate in the overview). The source was not asked. data carries retry_after (seconds) and the window, and Retry-After is sent.',
            '502.api.error.external_request_failed' => 'The outbound request to the endpoint under test did not complete (DNS, TLS, connection or timeout). The transport error is in the message and in data.error, a certificate refused or not checkable said in the words uploadMedia uses; data holds the endpoint and duration_ms.'
        ],
        'notes' => 'This makes a server-side (PHP) request to the external API. Useful for testing auth configuration and endpoint availability without client-side CORS issues. An endpoint that asks for an API key is called as a page\'s resolver calls it: with the project\'s preview key, for the server it was saved for and no other; data.request.key says stored, or typed when authToken took its place, which goes to the server of origin, else of the API\'s address, and to no other. The credential sent is masked in data.request.headers (Bearer ***, Basic ***, or *** for an API key), while the request itself carries the real value. Every header the headers parameter adds is shown *** as well; the headers registered with the endpoint are shown as they are. authToken, headers and testData are secret parameters: read from the body alone, and never logged. data.response is as the API answered, but for the credential this test sent: where the API repeats it, in a header or in the body, as it is or as JSON, HTML or an address spells it, *** stands in its place (from eight characters). PATH PARAMETERS: a value supplied in pathParams is substituted; an OPTIONAL one that is omitted has its path segment removed (along with the preceding segment when that segment is a literal equal to the parameter name — the key/value path-pair convention), so the request stays valid. A REQUIRED one that is omitted is deliberately left as the literal :name in the URL this command reports, because seeing it is how the omission surfaces in a test panel. Same rule as QS.fetch and the server-side resolver — qs_api_substitute_path() in src/functions/apiRegistry.php.'
    ],
    
    // ==========================================
    // SNIPPET MANAGEMENT
    // ==========================================
    
    'listSnippets' => [
        'description' => 'Lists all available snippets (core + project). Returns snippets organized by category with metadata for display in the Visual Editor.',
        'method' => $__help_methods['listSnippets'],
        'parameters' => [
            'project' => ['required' => false, 'type' => 'string', 'description' => 'Optional echo of the project in the URL marker. See project.mismatch.']
        ],
        'example_get' => 'GET /management/p/<projectId>/listSnippets [HTTP 200 snippets.list_success]',
        'success_response' => [
            'status' => 200,
            'code' => 'snippets.list_success',
            'message' => 'Found 2 snippet(s)',
            'data' => [
                'snippets' => [
                    [
                        'id' => 'navbar-basic',
                        'name' => 'Basic Navbar',
                        'category' => 'nav',
                        'description' => 'Simple horizontal navigation bar with logo and links',
                        'source' => 'core',
                        'hasTranslations' => true,
                        'hasCss' => true,
                        'file' => 'navbar-basic.json'
                    ],
                    [
                        'id' => 'contact-form',
                        'name' => 'Contact Form',
                        'category' => 'forms',
                        'description' => 'Basic contact form with name, email and message fields',
                        'source' => 'core',
                        'hasTranslations' => true,
                        'hasCss' => true,
                        'file' => 'contact-form.json'
                    ]
                ],
                'byCategory' => [
                    'forms' => [
                        [
                            'id' => 'contact-form',
                            'name' => 'Contact Form',
                            'category' => 'forms',
                            'description' => 'Basic contact form with name, email and message fields',
                            'source' => 'core',
                            'hasTranslations' => true,
                            'hasCss' => true,
                            'file' => 'contact-form.json'
                        ]
                    ],
                    'nav' => [
                        [
                            'id' => 'navbar-basic',
                            'name' => 'Basic Navbar',
                            'category' => 'nav',
                            'description' => 'Simple horizontal navigation bar with logo and links',
                            'source' => 'core',
                            'hasTranslations' => true,
                            'hasCss' => true,
                            'file' => 'navbar-basic.json'
                        ]
                    ]
                ],
                'categoryNames' => [
                    'nav' => 'Navigation',
                    'forms' => 'Forms',
                    'cards' => 'Cards',
                    'layouts' => 'Layouts',
                    'content' => 'Content',
                    'lists' => 'Lists',
                    'other' => 'Other'
                ],
                'counts' => [
                    'total' => 2,
                    'core' => 2,
                    'personal' => 0,
                    'project' => 0
                ],
                'project' => 'h4w8tn3ra'
            ]
        ],
        'error_responses' => [
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.'
        ],
        'notes' => 'Each row\'s source names its tier: core (shipped, read-only; it can be duplicated to the project), personal (the caller\'s own library) or project. Personal and project snippets can be edited and deleted.'
    ],
    
    'getSnippet' => [
        'description' => 'Gets a single snippet by ID with its structure, translations, the classes and ids it uses, and the CSS it saved. Used for preview and insertion.',
        'method' => $__help_methods['getSnippet'],
        'parameters' => [
            'id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Snippet ID (e.g., navbar-basic)',
                'example' => 'navbar-basic'
            ],
            'project' => ['required' => false, 'type' => 'string', 'description' => 'Optional echo of the project in the URL marker. See project.mismatch.']
        ],
        'example_get' => 'GET /management/p/<projectId>/getSnippet?id=navbar-basic [HTTP 200 snippets.get_success]',
        'success_response' => [
            'status' => 200,
            'code' => 'snippets.get_success',
            'message' => 'Snippet loaded: Basic Navbar',
            'data' => [
                'id' => 'navbar-basic',
                'name' => 'Basic Navbar',
                'category' => 'nav',
                'description' => 'Simple horizontal navigation bar with logo and links',
                'structure' => [
                    'tag' => 'nav',
                    'params' => [
                        'class' => 'qs-snippet-navbar'
                    ],
                    'children' => []
                ],
                'translations' => [
                    'en' => [
                        'snippet.navbar.home' => 'Home'
                    ],
                    'fr' => [
                        'snippet.navbar.home' => 'Accueil'
                    ]
                ],
                'selectors' => [
                    'classes' => ['qs-snippet-navbar'],
                    'ids' => []
                ],
                'css' => '.qs-snippet-navbar { display: flex; }',
                'source' => 'core',
                'selectorStatus' => [
                    [
                        'selector' => '.qs-snippet-navbar',
                        'type' => 'class',
                        'exists' => false
                    ]
                ]
            ]
        ],
        'error_responses' => [
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.',
            '400.snippets.id_required' => 'Snippet ID is required.',
            '404.snippets.not_found' => 'No snippet with that id exists in this project.'
        ],
        'notes' => 'selectors lists the classes and ids the snippet uses, and selectorStatus says for each whether this project\'s stylesheet holds it now; both are absent for a snippet that uses none. css is present on a snippet that saved rules: a core snippet ships them, and createSnippet and duplicateSnippet save the rules its selectors have in the project\'s stylesheet at that moment. A snippet that places a component also answers previewStructure, with the component expanded and translations holding its keys.'
    ],
    
    'createSnippet' => [
        'description' => 'Creates a new user snippet in the project snippets folder. Used by "Save as Snippet" feature.',
        'method' => $__help_methods['createSnippet'],
        'parameters' => [
            'id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Unique snippet ID (alphanumeric with dashes)',
                'example' => 'my-custom-nav'
            ],
            'name' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Display name for the snippet',
                'example' => 'My Custom Navigation'
            ],
            'category' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Category folder: nav, forms, cards, layouts, content, lists or other (default other)',
                'example' => 'nav',
                'validation' => 'One of the snippet categories: nav, forms, cards, layouts, content, lists, other. There is no way to create another.'
            ],
            'description' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Optional description',
                'example' => 'Custom navigation with dropdown menus'
            ],
            'structure' => [
                'required' => true,
                'type' => 'object',
                'description' => 'The snippet structure (same format as component structure)',
                'example' => ['tag' => 'nav', 'children' => []]
            ],
            'translations' => [
                'required' => false,
                'type' => 'object',
                'description' => 'Translation keys used in the snippet',
                'example' => ['en' => ['key' => 'value']]
            ],
            'scope' => [
                'required' => false,
                'type' => 'string',
                'description' => "Where the snippet is stored. 'project' (default) puts it in the marker project's own snippets folder, visible to every member of that project. 'personal' puts it in the CALLER'S OWN library (<secure>/snippets/custom/<folder>/, the folder named by the SHA-256 of their user id), which they can reuse in any project they are a member of and which no other user can list, read, insert or delete. Any other value is refused with 400 validation.invalid_value.",
                'example' => 'personal'
            ],
            'project' => ['required' => false, 'type' => 'string', 'description' => 'Optional echo of the project in the URL marker. See project.mismatch.']
        ],
        'notes' => 'A structure carrying a tag the renderer would refuse (a blocked tag, or one that is not on the allowlist) is rejected with 400 validation.blocked_tag — the same TagRegistry policy the renderer and the compiler enforce. The project written to is bound to the URL marker; a body \'project\' that disagrees is refused with 400 project.mismatch. The snippet keeps a selectors list of the classes and ids it uses, those a component\'s call gives included, and a css field holding the rules they have in the project\'s stylesheet at that moment; either is left out when there is nothing to keep. Category folder is created if it does not exist. data.path is relative to the project for scope project, and <secure>/snippets/custom/<folder>/… for scope personal.',
        'example_post' => 'POST /management/p/<projectId>/createSnippet with body: {"id": "my-nav", "name": "My Nav", "category": "nav", "structure": {"tag": "nav"}, "scope": "personal"} [HTTP 201 snippets.create_success]',
        'success_response' => [
            'status' => 201,
            'code' => 'snippets.create_success',
            'message' => 'Snippet created: My Nav',
            'data' => [
                'id' => 'my-nav',
                'name' => 'My Nav',
                'category' => 'nav',
                'path' => '<secure>/snippets/custom/<folder>/nav/my-nav.json',
                'project' => 'h4w8tn3ra'
            ]
        ],
        'error_responses' => [
            '400.validation.invalid_format' => 'A component reference in the structure is not a bare component name. It must start with a letter, then letters, digits, hyphens and underscores, up to 64 characters - never a path. errors[0].expected states the rule.',
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.',
            '400.snippets.id_required' => 'Snippet ID is required.',
            '400.snippets.invalid_id' => 'Snippet ID must start with a letter and contain only letters, numbers, dashes, and underscores.',
            '400.snippets.name_required' => 'Snippet name is required.',
            '400.snippets.structure_required' => 'Snippet structure is required.',
            '400.validation.blocked_tag' => 'Tag is not allowed (security restriction).',
            '400.validation.invalid_value' => 'scope is neither project nor personal. errors[0].allowed lists the two values. Or category is not one of the snippet categories; errors[0].allowed lists them.',
            '400.validation.invalid_type' => 'id, name, description or project is neither a string nor a number; structure, translations or one of its languages is no object. errors[0].field names it.',
            '409.snippets.already_exists' => 'A snippet with this ID already exists.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.snippets.save_failed' => 'The snippet passed validation but could not be written to the project. The underlying reason is returned in the message.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ]
    ],
    
    'deleteSnippet' => [
        'description' => 'Deletes a user snippet from the project. Core snippets cannot be deleted.',
        'method' => $__help_methods['deleteSnippet'],
        'parameters' => [
            'id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Snippet ID to delete',
                'example' => 'my-custom-nav'
            ],
            'project' => ['required' => false, 'type' => 'string', 'description' => 'Optional echo of the project in the URL marker. See project.mismatch.']
        ],
        'example_delete' => 'DELETE /management/p/<projectId>/deleteSnippet?id=my-custom-nav [HTTP 200 snippets.delete_success]',
        'success_response' => [
            'status' => 200,
            'code' => 'snippets.delete_success',
            'message' => 'Snippet deleted: my-custom-nav',
            'data' => [
                'id' => 'my-custom-nav',
                'project' => 'h4w8tn3ra'
            ]
        ],
        'error_responses' => [
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.',
            '400.snippets.id_required' => 'Snippet ID is required.',
            '403.snippets.cannot_delete_core' => 'Cannot delete core snippets. Use duplicateSnippet to create an editable copy.',
            '404.snippets.not_found' => 'No snippet with that id exists in the project or the caller\'s personal library.',
            '500.server.delete_failed' => 'The snippet was found and its file could not be removed.'
        ],
        'notes' => 'Resolves the id in the project first, then in the caller\'s personal library. Returns 403 when the id resolves to a core snippet.'
    ],
    
    'duplicateSnippet' => [
        'description' => 'Duplicates a snippet (a core one, to make it editable) into the project snippets folder, under a new ID, in the category of the one it copies ("other" when that is none of QuickSite\'s).',
        'method' => $__help_methods['duplicateSnippet'],
        'parameters' => [
            'id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'ID of the snippet to duplicate',
                'example' => 'navbar-basic'
            ],
            'newId' => [
                'required' => false,
                'type' => 'string',
                'description' => 'New ID for the duplicate (defaults to <id>-copy, then <id>-copy-2 and so on)',
                'example' => 'my-navbar'
            ],
            'newName' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Display name for the duplicate (defaults to "Copy of <source name>")',
                'example' => 'My Navbar'
            ],
            'project' => ['required' => false, 'type' => 'string', 'description' => 'Optional echo of the project in the URL marker. See project.mismatch.']
        ],
        'example_post' => 'POST /management/p/<projectId>/duplicateSnippet with body: {"id": "navbar-basic", "newId": "my-navbar"} [HTTP 201 snippets.duplicate_success]',
        'success_response' => [
            'status' => 201,
            'code' => 'snippets.duplicate_success',
            'message' => 'Snippet duplicated: Copy of Basic Navbar',
            'data' => [
                'sourceId' => 'navbar-basic',
                'newId' => 'my-navbar',
                'name' => 'Copy of Basic Navbar',
                'category' => 'nav',
                'path' => 'snippets/nav/my-navbar.json',
                'project' => 'h4w8tn3ra',
                'note' => 'Core snippet CSS not copied. Adapt classes to use your project styles.'
            ]
        ],
        'error_responses' => [
            '400.snippets.id_required' => 'Missing id parameter',
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.',
            '400.snippets.invalid_id' => 'New ID must start with a letter and contain only letters, numbers, dashes, and underscores.',
            '400.validation.invalid_type' => 'newId, newName or project is neither a string nor a number. errors[0].field names it.',
            '404.snippets.source_not_found' => 'Source snippet not found.',
            '409.snippets.already_exists' => 'A snippet with the requested new id already exists in this project.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.snippets.save_failed' => 'The copy could not be written to the project. The underlying reason is returned in the message.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'The copy does not carry the source\'s css: it keeps the rules its classes and ids have in this project\'s stylesheet at that moment, and data.note says so for a core source (null otherwise). Edit the structure JSON directly or use Visual Editor.'
    ],
    
    'insertSnippet' => [
        'description' => 'Inserts a snippet into a page or component structure. Generates unique textKeys for all nodes and merges translations into project files.',
        'method' => $__help_methods['insertSnippet'],
        'parameters' => [
            'snippetId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'ID of the snippet to insert',
                'example' => 'navbar-basic'
            ],
            'type' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Target structure type: page, component, menu, footer',
                'example' => 'page'
            ],
            'name' => [
                'required' => 'conditional',
                'type' => 'string',
                'description' => 'Target name (page name or component name). Required for type page and component; ignored for menu and footer.',
                'example' => 'home',
                'validation' => 'A page is named by its route path: each segment letters, digits, hyphens and underscores, or ":" and a parameter name (products/:slug); an existing route or a special page (404, 500, 403, 401); at most 200 bytes; no "..", backslash or NUL byte (the rule every page command shares). A component: a letter, then letters, digits, hyphens and underscores, up to 64 characters, never a path (the rule every component command shares, and the one a page places a component by).'
            ],
            'targetNodeId' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Target node ID (dot-separated path like 0.2.1), or the literal "root" for the structure\'s root',
                'example' => '0.2'
            ],
            'position' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Insertion position: inside (the snippet becomes the target\'s first children), before, after. Default: after. Forced to inside when targetNodeId is the literal "root". Inside a target that cannot hold children (a component call, a text node, or a void element such as img, input or br) is refused with 400 operation.failed.',
                'example' => 'inside'
            ],
            'project' => ['required' => false, 'type' => 'string', 'description' => 'Optional echo of the project in the URL marker. See project.mismatch.']
        ],
        'example_post' => 'POST /management/p/<projectId>/insertSnippet with body: {"snippetId": "navbar-basic", "type": "page", "name": "home", "targetNodeId": "0", "position": "inside"} [HTTP 200 snippets.inserted]',
        'success_response' => [
            'status' => 200,
            'code' => 'snippets.inserted',
            'message' => 'Snippet inserted successfully',
            'data' => [
                'snippetId' => 'navbar-basic',
                'snippetName' => 'Basic Navbar',
                'newNodeId' => '0.1',
                'newNodeIds' => ['0.1'],
                'position' => 'after',
                'targetNodeId' => '0.0',
                'translationsAdded' => 3,
                'keyMapping' => ['snippet.navbar.home' => 'home.item3'],
                'html' => '<nav class="qs-snippet-navbar">...</nav>'
            ]
        ],
        'error_responses' => [
            '500.server.internal_error' => 'The translation file could not be encoded as JSON.',
            '400.operation.failed' => 'Failed to insert snippet: inside (or at "root") a target that cannot hold children — a component call, a text node, or a void element such as img, input or br: "The target node is an img element, which cannot hold children" (at "root": "The structure root is …").',
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '400.project.required' => 'No project marker on the request. This command is project-scoped: target a project with /management/p/<projectId>/.',
            '400.snippets.no_structure' => 'Snippet has no structure defined. A root of the snippet\'s structure is not a node.',
            '400.validation.invalid_format' => 'targetNodeId is neither a dot-separated node ID nor "root". Structure too deeply nested (max 50 levels). A page name with "..", a backslash or a NUL byte (reason path_traversal_attempt), or a segment outside the page-name rule; a component name with "..", a slash, a backslash or a NUL byte (reason path_traversal_attempt), or outside the component-name rule (reason invalid_component_reference, errors[0].expected states it). Or a word it writes clashes with the shape of a words file (a word where a group of words must go, or a group where a word goes), in the language\'s file or in default.json: the message is the clash\'s own words, as setTranslationKeys gives them, errors[] and data.collisions name each clash, and nothing was written, the structure included.',
            '400.validation.invalid_position' => 'Position must be: before, after, or inside.',
            '400.validation.invalid_type' => 'Invalid structure type. Must be: page, menu, footer, or component. A page name, snippetId or project that is neither a string nor a number (a number is read as its string form): errors[0].field names it.',
            '400.validation.name_required' => 'Name is required for page/component structures.',
            '400.validation.snippet_required' => 'Snippet ID is required.',
            '400.validation.target_required' => 'Target node ID is required.',
            '404.snippets.not_found' => 'No snippet with that id exists in this project.',
            '404.structure.not_found' => 'Page structure not found. Structure file not found.',
            '413.validation.size_limit_exceeded' => 'A file this command writes would pass the size cap for its kind (max_file_bytes.<kind> in <secure>/management/config/quota.php; a file already over a lowered cap may still shrink). data names the kind, the file, its size, the cap and the setting. Nothing was written.',
            '500.server.file_write_failed' => 'Failed to write structure file; the snippet\'s words written are put back.',
            '500.structure.invalid' => 'Invalid structure JSON.',
            '400.validation.invalid_length' => 'A page name longer than 200 bytes.',
            '404.route.not_found' => 'The page is neither a route of the project nor a special page; data.available_routes and data.special_pages list both.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.',
            '400.validation.unsafe_param' => 'A node of the structure about to be written holds an attribute the write gate refuses: a name outside letters, digits, underscore, colon and hyphen, a raw on* handler (use {{call:...}} syntax), a disallowed URL scheme (only http, https, mailto, tel), a data-bind-attr naming an attribute a binding cannot write (an event handler, srcdoc, a name outside those characters, a name starting data-consent-, an iframe\'s src or sandbox, or a meta\'s content or http-equiv), a meta refreshing the page to an address with a disallowed URL scheme (its http-equiv refresh, and the address in its content), two names that differ only in case, or a part of another kind than a page reads (a tag, a textKey or a component that is no text; params, children, data or __enums__ that are no list and no object; a child that is no node; an attribute whose value is a list or an object: reason invalid_type). errors[0] names the node and the attribute, and gives the reason. Nothing is written.'
        ],
        'notes' => 'Every root of the snippet is inserted, in order, at the position asked (a snippet whose structure is a list of nodes has several roots): newNodeId names the first, newNodeIds every one, and html holds every root\'s HTML in order. Each translatable value (a text node\'s key, the key of a translatable attribute — alt, placeholder, title, aria-label, aria-placeholder or aria-description —, a component\'s text variable, typed as listComponents types it) gets a new key {prefix}.item{N}, numbered on from the highest the project holds and from one root to the next. A raw value (__RAW__) is kept as written: no key, no translation. The snippet\'s translations are written under the new keys in the project\'s languages through the shared translation writer, the default language first (copied into default.json) and every other listed language that has its own file (never a file of a language the project no longer lists), one for each new key (a key the snippet uses twice is written for both copies; keyMapping names the last), only once the insert passes every check and before the structure, so a refused insert writes nothing. Before, after and inside a node follow the one rule every positional insert shares. targetNodeId "root" inserts at the structure\'s root, by the one rule every command that inserts there shares: a structure whose root is a list of nodes (every page, menu and footer) takes the new node as its first entry; one whose root is a single node (a component) takes it as its first child, and an empty component takes it inside a plain <div>; either way its id is "0". A root that cannot hold children (a component call, a text node, a void element such as img) is refused with 400 operation.failed.'
    ],

    'injectSnippetCss' => [
        'description' => 'Injects a snippet\'s saved CSS into the stylesheet of the project in the URL marker. Two modes: "missing" adds only rules for selectors not found in the current stylesheet; "replace" removes existing matching rules and re-adds the snippet\'s full CSS block.',
        'method' => $__help_methods['injectSnippetCss'],
        'parameters' => [
            'id' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Snippet ID to read CSS from',
                'example' => 'hero-centered'
            ],
            'mode' => [
                'required' => true,
                'type' => 'string',
                'description' => 'Injection mode: "missing" (add only missing selectors) or "replace" (remove existing + re-add all)',
                'example' => 'missing'
            ],
            'project' => [
                'required' => false,
                'type' => 'string',
                'description' => 'Echo-check only. The project written to is ALWAYS the one in the URL marker (/management/p/<projectId>/injectSnippetCss); this parameter cannot select a different one. Supply it and it must match the marker, or the call is refused with 400 project.mismatch.',
                'example' => 'my-project'
            ]
        ],
        'example_post' => 'POST /management/p/<projectId>/injectSnippetCss with body: {"id": "hero-centered", "mode": "missing"} [HTTP 200 snippets.css_injected]',
        'success_response' => [
            'status' => 200,
            'code' => 'snippets.css_injected',
            'message' => 'CSS added successfully',
            'data' => [
                'injected' => ['.hero', '.hero-logo', '.hero-subtitle'],
                'mode' => 'missing',
                'snippetId' => 'hero-centered',
                'project' => 'my-project'
            ],
            'note' => '200 snippets.css_already_present: All CSS selectors already exist in the project stylesheet. 200 snippets.css_nothing_to_inject: No CSS rules to inject.'
        ],
        'error_responses' => [
            '400.snippets.id_required' => 'Snippet ID is required',
            '400.snippets.invalid_mode' => 'Mode must be "missing" or "replace"',
            '400.validation.invalid_type' => 'id or project is neither a string nor a number. errors[0].field names it.',
            '400.snippets.no_css' => 'This snippet has no saved CSS to inject',
            '400.project.required' => 'No project targeted - use /management/p/<projectId>/injectSnippetCss',
            '404.snippets.not_found' => 'Snippet not found',
            '400.project.mismatch' => 'The project named in the body does not match the project in the URL marker. The marker decides; a disagreeing echo is refused rather than ignored.',
            '413.validation.size_limit_exceeded' => 'Injecting this snippet would take the project stylesheet past 512 KB, the ceiling every CSS writer enforces.',
            '400.validation.security' => 'The snippet\'s CSS, or the block as it will be written (its comment names the snippet id), fails the stylesheet scan (see editStyles); errors[0].field and errors[0].pattern say where and what. Nothing is written.',
            '500.server.file_write_failed' => 'Failed to write stylesheet.',
            '507.quota.storage_exceeded' => 'The project owner is already over their storage quota and this change makes files larger; a change that keeps their size or shrinks them is accepted. Charged to the owner, so the refusal is generic when the caller is not that owner. Nothing was written.'
        ],
        'notes' => 'Writes to both the live public stylesheet and the project backup in <secure>/projects/. Includes :root variables referenced by injected rules. In "replace" mode, only global-scope rules are removed (media query rules are left untouched). The snippet\'s CSS and the block written pass the stylesheet scan every CSS writer runs (see editStyles) — a project snippet can arrive in an imported archive. The block is written where a new rule goes (see setStyleRule): before the first top-level @media block, so it never overrides a width block.'
    ],

    'getIframeSandbox' => [
        'description' => 'Read the INSTALL-WIDE embed sandbox policy that governs every project\'s <iframe> elements. Returns the allowlisted hosts with the sandbox tokens each is granted, the default policy applied to unlisted hosts, and the tokens that are always allowed or never allowed.',
        'method' => $__help_methods['getIframeSandbox'],
        'parameters' => [],
        'example_get' => 'GET /management/p/<projectId>/getIframeSandbox [HTTP 200 operation.success]',
        'success_response' => [
            'status' => 200,
            'code' => 'operation.success',
            'data' => [
                'default' => [],
                'hosts' => [
                    [
                        'name' => 'example.com',
                        'parameters' => ['allow-scripts', 'allow-same-origin']
                    ]
                ],
                'valid_permissions' => ['allow-scripts', 'allow-same-origin', 'allow-forms', 'allow-popups', 'allow-modals', 'allow-orientation-lock', 'allow-pointer-lock', 'allow-presentation', 'allow-downloads'],
                'never_allowed' => ['allow-top-navigation', 'allow-top-navigation-by-user-activation', 'allow-top-navigation-to-custom-protocols', 'allow-popups-to-escape-sandbox']
            ]
        ],
        'error_responses' => [],
        'notes' => 'Read-only, and the same on every project marker: the policy is INSTALL-WIDE and set at deployment (in the deployment\'s embed policy config file), not per project. No command or panel control changes it. An empty default ([]) is the bare sandbox — it blocks everything. hosts is an array of {name, parameters}; domain matching is CSP-style, so the iframe src host must equal a name or end with .{name} (example.com above is illustrative, not this install\'s policy). Only <iframe> is governed.'
    ],
];

/**
 * The routed command surface, read from its source rather than restated here.
 *
 * The two indexes this feeds — the command total and the category map — were
 * hand-maintained lists, and both fell behind the surface they described. A
 * derived index cannot disagree with what it counts: a command added to
 * routes.php and categories.php appears here with no edit to this file, and one
 * that has no documentation entry is REPORTED as undocumented rather than
 * quietly left out of the count.
 *
 * Both sources are shipped engine config, identical on every installation, so
 * nothing deployment-specific reaches the response.
 *
 * @return array{routed:string[], categories:array<string,array>}
 */
function __help_command_surface(): array {
    // The dispatcher has already loaded the routable allowlist for this
    // request; fall back to the file for an in-process caller that has not.
    if (defined('ROUTES_MANAGEMENT')) {
        $routed = ROUTES_MANAGEMENT;
    } else {
        $routesPath = __DIR__ . '/../routes.php';
        $routed = file_exists($routesPath) ? require $routesPath : [];
    }
    $routed = is_array($routed) ? array_keys($routed) : [];

    // loadCategoriesConfig() is the shared reader; it is
    // what the access check itself resolves a command through, so this
    // index and the authorization it describes cannot drift apart.
    require_once dirname(__DIR__, 2) . '/src/functions/commandCategories.php';
    $categories = loadCategoriesConfig();

    $index = [];
    foreach ($categories as $name => $def) {
        $entry = ['scope' => $def['scope'] ?? 'project'];
        if (isset($def['access'])) {
            $entry['access'] = $def['access'];
        }
        $entry['commands'] = array_values($def['commands'] ?? []);
        $index[$name] = $entry;
    }

    return ['routed' => $routed, 'categories' => $index];
}

/**
 * Per-command category, scope and access, derived from the same category map the
 * access check resolves through.
 *
 * WHY THIS EXISTS. Whether a call needs the project marker
 * (`/management/p/<projectId>/<command>`) or not is the single fact that decides
 * whether it succeeds at all, and `help` did not carry it — a caller reading the
 * self-documenting endpoint could learn a command's parameters, its method, its
 * responses and its errors, and still get `400 project.required` because nothing
 * told them which URL shape to use.
 *
 * DERIVED, never hand-listed. `categories.php` already records the scope of every
 * command; a second list here would be a third copy of the same fact and the one
 * that goes wrong. `null` means the command is in no category at all, which is a
 * configuration defect rather than a scope — it is surfaced rather than guessed,
 * because guessing "project" would send a caller to a URL shape nothing accepts.
 *
 * The category is what a command is granted by: the user interface is handed it with
 * the command's name, and the shipped implementation's roles grant categories
 * (__help_role_system()).
 *
 * @return array<string, array{category:string, scope:string|null, access:string|null}>
 */
function __help_command_scopes(): array {
    $surface = __help_command_surface();
    $map = [];
    foreach ($surface['categories'] as $name => $def) {
        foreach ($def['commands'] as $cmd) {
            $map[$cmd] = [
                'category' => $name,
                'scope'    => $def['scope'] ?? null,
                'access'   => $def['access'] ?? null,
            ];
        }
    }
    return $map;
}

/**
 * What the shipped implementation's roles grant, written out here as every answer of its
 * is: the lists of <secure>/user-examples/settings/roles.php.example, the roles in order,
 * the lowest first. `help` reads no file of an implementation, so it says the same on an
 * installation whose deployer took the example away. A category that joins a role's list
 * there joins it here. `agents` is no role: what an agent, a program that calls for a
 * person, may be given at all, whatever its role grants.
 */
const HELP_SHIPPED_SIGNED_IN = ['projects.create'];
const HELP_SHIPPED_AGENTS = [
    'documentation', 'projects.list', 'content.read', 'config.read', 'content.write',
    'translation.write', 'route.write', 'media.write', 'interaction.write', 'privacy.manage',
    'style.write', 'build', 'resolver.manage', 'api.manage', 'project.data',
];
const HELP_SHIPPED_ROLES = [
    'viewer' => ['content.read', 'project.propose', 'project.roster'],
    'editor' => [
        'content.read', 'config.read', 'content.write', 'translation.write', 'route.write',
        'media.write', 'interaction.write', 'privacy.manage', 'project.propose', 'project.roster',
    ],
    'designer' => [
        'content.read', 'config.read', 'content.write', 'translation.write', 'route.write',
        'media.write', 'interaction.write', 'privacy.manage', 'style.write', 'project.propose',
        'project.roster',
    ],
    'developer' => [
        'content.read', 'config.read', 'content.write', 'translation.write', 'route.write',
        'media.write', 'interaction.write', 'privacy.manage', 'style.write', 'build',
        'resolver.manage', 'project.propose', 'project.roster',
    ],
    'admin' => [
        'content.read', 'config.read', 'content.write', 'translation.write', 'route.write',
        'media.write', 'interaction.write', 'privacy.manage', 'style.write', 'build',
        'resolver.manage', 'api.manage', 'api.keys', 'oauth.manage', 'project.data', 'history',
        'project.settings', 'project.members', 'project.propose', 'project.roster',
    ],
    'owner' => '*',
];

/**
 * What the shipped implementation's roles grant: the roles in order, the lowest first,
 * each with its categories; what everyone signed in is given that concerns no project; and
 * what an agent may be given. A caller finds the least role a command takes by reading its
 * category down the list.
 *
 * The same on every installation: a deployer's own file is named, never read.
 *
 * @return array{note:string, signed_in:string[], agents:string[], roles:array<int, array{role:string, grants:string[]|string}>, settings_file:string}
 */
function __help_role_system(): array {
    $roles = [];
    foreach (HELP_SHIPPED_ROLES as $role => $grants) {
        $roles[] = ['role' => $role, 'grants' => $grants];
    }
    return [
        'note' => 'Who may run a command is asked of the installation\'s implementation of the user interface, with the command\'s category, on every call but those of a command whose access is any. The shipped one answers by role: a person holds one role in each of their projects, and this is what each role grants as shipped, the lowest role first. To find the least role a project\'s command takes, read its category down the list; * is every category of a project. signed_in is no role: it is what everyone signed in is granted of the commands that concern no project, those whose access is grant. agents is no role either: an agent, a program that calls for a person (authentication.agents), holds one of the roles below owner, and runs what that role grants, its person may run and this list holds; a category that is not in it is given to none. The roles are fixed, and no command changes what one grants: a deployer does, in settings_file. An installation with an implementation of its own may know none of them.',
        'signed_in' => HELP_SHIPPED_SIGNED_IN,
        'agents' => HELP_SHIPPED_AGENTS,
        'roles' => $roles,
        'settings_file' => '<secure>/user/settings/roles.php: what a deployer changes of these lists; each key left out keeps the shipped list of <secure>/user-examples/settings/roles.php.example',
    ];
}

/**
 * Stamp one documentation entry with the category it is granted by and how it must be
 * addressed, and mark each of its parameters that carries a secret.
 *
 * `endpoint` is the URL shape rather than a URL: no host, no resolved path, and
 * `<projectId>` left as a placeholder. `help` answers before authentication and
 * must read identically on every installation.
 *
 * $forJson is the answer sent over HTTP, where an empty `parameters` is an object like
 * any other: JSON would write the empty PHP array as a list. A PHP reader of an entry
 * (a workflow's steps, a prompt, a page reading installation:help) always gets an array.
 */
function __help_with_scope(string $command, array $entry, array $scopes, bool $forJson = false): array {
    $scope  = $scopes[$command]['scope']  ?? null;
    $access = $scopes[$command]['access'] ?? null;

    $entry['category'] = $scopes[$command]['category'] ?? null;
    $entry['scope'] = $scope;
    if ($access !== null) {
        $entry['access'] = $access;
    }
    // A parameter that carries a secret (secretParameters.php, the one list) is
    // marked: the engine reads it from the request's body alone, and the
    // console draws it masked and never sends it in an address.
    require_once dirname(__DIR__, 2) . '/src/functions/secretParameters.php';
    foreach (qs_secret_parameters($command) as $name) {
        if (isset($entry['parameters'][$name]) && is_array($entry['parameters'][$name])) {
            $entry['parameters'][$name]['secret'] = true;
        }
    }
    $entry['endpoint'] = $scope === 'global'
        ? '/management/' . $command
        : ($scope === 'project' ? '/management/p/<projectId>/' . $command : null);

    if ($forJson && $entry['parameters'] === []) {
        $entry['parameters'] = new stdClass();
    }
    return $entry;
}

/**
 * Command function for internal execution via CommandRunner
 *
 * @param array $params Body parameters (unused for this command)
 * @param array $urlParams URL segments - [0] = command name (optional)
 * @param bool $forJson The answer is sent over HTTP (see __help_with_scope())
 * @return ApiResponse
 */
function __command_help(array $params = [], array $urlParams = [], bool $forJson = false): ApiResponse {
    // Access the commands defined in global scope
    $commands = $GLOBALS['__help_commands'];
    
    // Check if specific command requested via URL segment
    if (!empty($urlParams) && isset($urlParams[0])) {
        $cmd = $urlParams[0];
        
        if (isset($commands[$cmd])) {
            return ApiResponse::create(200, 'operation.success')
                ->withMessage('Command documentation retrieved')
                ->withData(__help_with_scope($cmd, $commands[$cmd], __help_command_scopes(), $forJson));
        } else {
            return ApiResponse::create(404, 'route.not_found')
                ->withMessage("Command documentation not found")
                ->withData([
                    'requested_command' => $cmd,
                    'available_commands' => array_keys($commands)
                ]);
        }
    }

    // Build an array-form companion to `commands` for list-rendering
    // consumers (e.g. response bindings with renderMode:'componentList',
    // which require an array, not an object map). Keys promoted to a
    // `name` field; method lowercased so it matches the lowercase keys
    // most component __enums__ tables declare. Lossy on purpose — the
    // primary `commands` object map keeps the full per-command schema
    // for any tool that needs deep details.
    // Every entry carries its category and how it must be addressed, from the same
    // category map the access check reads — see __help_command_scopes().
    $scopes = __help_command_scopes();
    foreach ($commands as $cmdName => $cmdDef) {
        $commands[$cmdName] = __help_with_scope($cmdName, $cmdDef, $scopes, $forJson);
    }

    $commandsList = [];
    foreach ($commands as $cmdName => $cmdDef) {
        $methodLower = isset($cmdDef['method']) ? strtolower((string)$cmdDef['method']) : 'get';
        // Whichever example the entry has, under whichever verb it names.
        $exampleStr = '';
        foreach ($cmdDef as $key => $value) {
            if (strpos((string) $key, 'example') === 0 && is_string($value)) {
                $exampleStr = $value;
                break;
            }
        }
        $commandsList[] = [
            'name'        => $cmdName,
            'method'      => $methodLower,
            'scope'       => $cmdDef['scope'] ?? null,
            'endpoint'    => $cmdDef['endpoint'] ?? null,
            'description' => $cmdDef['description'] ?? '',
            'example'     => $exampleStr,
        ];
    }

    // The routable surface and its category map, derived from the same files the
    // dispatcher and the access check read. `total` counts the entries this
    // response actually carries; `command_surface` says how that compares to the
    // routable set, so a command with no entry is named rather than silently
    // absent from both numbers.
    $surface = __help_command_surface();
    $documented = array_values(array_intersect($surface['routed'], array_keys($commands)));

    // Return all commands if no specific command requested
    return ApiResponse::create(200, 'operation.success')
        ->withMessage('All command documentation retrieved')
        ->withData([
            'commands' => $commands,
            'commandsList' => $commandsList,
            'total' => count($commands),
            // NAMES the constant, never its value. `help` answers before
            // authentication and must read identically on every installation, so
            // it states no deployment-specific fact: not the request origin, not
            // the folder space, not a resolved path. Also removes the last piece
            // of request-derived text in this payload — every byte below is a
            // compile-time literal, so nothing a caller sends can be reflected.
            'base_url' => '<PUBLIC_FOLDER_SPACE>/management',
            'base_url_note' => 'A placeholder, not a literal path: PUBLIC_FOLDER_SPACE is the subdirectory this installation serves its public files from, and it is empty by default. Compose requests against the origin and folder space you already used to reach this endpoint.',
            'command_surface' => [
                'routed' => count($surface['routed']),
                'documented' => count($documented),
                'undocumented' => array_values(array_diff($surface['routed'], array_keys($commands))),
                'note' => 'routed is every command the dispatcher will accept; documented is how many of those this response carries an entry for. undocumented names the difference and is empty when the two agree.'
            ],
            'command_categories' => $surface['categories'],
            'authentication' => [
                'required' => true,
                'account_door' => 'What is about a person alone is no command: it is answered at /management/account/<name> by the installation\'s implementation of the user interface. Every name takes POST, with a JSON object or a form as its body; whoAmI, accountOptions, allowance and guide answer GET. A POST from a page of another origin is refused: 403 request.cross_site even when the CORS settings allow that origin (an origin they do not allow is refused before, as at every /management/ address, 403 cors.origin_not_allowed). The fields of a POST are read from its body alone: a POST whose address carries a query string is refused 400 request.fields_in_address, after the origin and the method, each field named in errors[] and no value repeated. This reference lists no operation: GET /management/account/accountOptions answers what the installation offers (operations, first_run, sign_in_elsewhere, login_chosen, account_elsewhere)',
                'sign_in' => 'With the shipped implementation: POST /management/account/signIn with {login, password} answers 200 account.signed_in, sets the session cookie and returns the session\'s token as data.token; POST /management/account/signOut ends the session, /management/account/signOutEverywhere every session of the account. An installation whose accountOptions lists no signIn signs people in elsewhere: sign_in_elsewhere says where, when it gives an address',
                'who_am_i' => 'GET /management/account/whoAmI answers the caller\'s user id, display name and the seconds left before the session ends; 401 access.not_recognized for nobody',
                'allowance' => 'GET /management/account/allowance answers 200 account.allowance with the caller\'s own figures: data.storage is {total, used}, total the bytes they may hold or null for no limit, used a list of {label, amount}, this installation\'s own entry first, then what other apps hold of the same total; or null where the installation\'s implementation keeps no storage. data.credits is null. To an agent that calls for a person, data.agent too: {budget, spent, left}, see limits.agent_changes. Asking spends nothing. 401 access.not_recognized for nobody',
                'cookie' => 'The session cookie a sign-in sets is a person\'s credential - a command-line client needs a cookie jar (curl -c jar -b jar). Its name is the implementation\'s',
                'header' => 'Authorization: Bearer <token> - a person\'s session needs it alongside the cookie; it proves the caller is the one the session was handed to, which is what keeps a cookie-authenticated API safe from cross-site request forgery. An agent sends its own token in this header, and no cookie (agents)',
                'session_token_format' => 'With the shipped implementation, 64 hex characters; it grants nothing on its own, and lives exactly as long as the session',
                'public_commands' => ['help'],
                'unauthorized' => '401 auth.unauthorized answers a command from nobody, with one message whatever was missing or refused (no cookie, no header, another session\'s token, an idle session, a disabled account, an agent\'s token that has ended): a person signs in again, an agent stops and tells its person. The answer carries WWW-Authenticate: Bearer, the scheme alone',
                'user_interface' => 'who calls is asked of the installation\'s implementation of the user interface on every request; while that implementation cannot be used, every command answers 500 server.internal_error, help included, and the reason is in the PHP error log',
                'registration' => 'With the shipped implementation: POST /management/account/register with {display_name, password} creates an account while its register setting is on (off as shipped); flood-controlled; the answer gives the username assigned to the account (data.login), once: four consonants, an underscore and six digits; sign in afterwards',
                'find_people' => 'With the shipped implementation: POST /management/account/findPeople with {display_name} answers the accounts whose whole display name is that one, in any case, as data.matches, each {user_id, name}: the user_id inviteMember and proposeMember take. It is offered while its find_people setting is on, and limited for each person, every search counting: 30 in 60 minutes as shipped, then 429 account.throttled with the seconds to wait in data.retry_after. The people one works with are a list of one\'s own there: listContacts, addContact with {user_id, display_name} and removeContact with {user_id}, each answering the whole list as data.contacts',
                'agents' => [
                    'what' => 'A program may call for a person, where the installation\'s implementation recognizes one: an agent, with a token of its own that counts for less than its person. A command runs for it when its person may run it at that moment and it was given it too, in the projects it is limited to; anything else answers 403 auth.forbidden, and so does every command about who belongs to a project, the nine about one\'s own included. listProjects answers its projects. switch_to selects none.',
                    'token' => 'Authorization: Bearer <token>, with no cookie: one that comes beside it is not read. It is sent to /management/ alone: a page of the panel or of a project reads no such header.',
                    'connect' => 'With the shipped implementation, while accountOptions lists connectAgent. The person is given a connection code (createAgentToken) and hands it to the program, which sends it with no credential: POST /management/account/connectAgent with {code} answers 202 account.agent_waiting with data.number, six digits to tell the person, and data.request, which is in this answer alone. The person compares that number with the one their own list shows and confirms it. The program asks again with {code, request}, data.retry_after seconds apart: 202 account.agent_waiting while the person has not answered, then 200 account.agent_connected with data.token, once: it is in no other answer. 403 account.agent_refused: the person said no. 410 account.agent_code_spent: nothing waits under this code, whether it was used, ran out or never was. 400 account.agent_code_miscopied: what was sent was copied wrongly, errors[0].field says which. Each step waits 10 minutes for the next one, as shipped.',
                    'door' => 'An agent is answered five names of the account door: GET whoAmI (data.agent, {id, name}; data.ends_in, the seconds before its token ends when nothing more is sent), GET allowance (what it may still spend), GET accountOptions, GET guide, and POST disconnect, with no field, by which it ends itself: 200 account.agent_disconnected, and what it sends from then on is nobody\'s, 401. Any other name answers it 403 account.not_for_agents. guide answers 200 account.guide with how to work here, filled with what is true at that moment: data.guide, a text to read before the first command and again whenever the way is lost, and data.session, its facts: the person, families (each category it may run, with its commands), and the projects, each with its families.',
                    'ends' => 'As shipped, a token ends once nothing was sent with it for the time its person chose, 4 hours to begin with, and 30 days after it was given whatever its use, each cut to what a session of the panel lasts; signing out leaves it. It ends at once when its person ends it, changes their password or signs out everywhere. A call made with it is then answered as anybody\'s: 401 auth.unauthorized for a command, 401 access.not_recognized at the account door. Another 401 is told apart, from what was sent alone: auth.token_miscopied, a token copied wrongly, to be read again where it is kept.',
                    'person' => 'The other names are the person\'s, signed in, and no agent\'s: createAgentToken {name, role, projects, idle_minutes, changes, same_address}, listAgentTokens, confirmAgent {id, number}, refuseAgent {id}, revokeAgentToken {id}, reconnectAgentToken {id}, removeAgentToken {id}, which takes one that has ended out of the list and refuses any other 409 account.agent_not_ended, setAgentBudget {id, changes}, setAgentDefaults {idle_minutes, changes}. The role is one below owner, and the token does no more in a project than its person may.',
                    'changes' => 'How many changes it may make, and what each answer says of them: limits.agent_changes. What it calls is in the history under its person, with its own name.',
                ],
                'cross_site' => 'A command a page of another origin sent is refused 403 request.cross_site, whatever its method and whoever is signed in: an Origin header that is not the admin panel\'s own, or a Sec-Fetch-Site of cross-site or same-site. A request whose Origin the CORS settings allow passes, unless an agent sent it: a page of another origin never calls with an agent\'s token. help never answers it. A script, another server and curl send neither header and pass',
                'role_system' => __help_role_system(),
                'introspection' => 'Each entry\'s category is what the command is granted by, and role_system says which role grants it as shipped. listMyMemberships says your role on each of your projects. This response documents every command, whoever asks: one you may not run in a project answers 403 auth.forbidden, as one sent for a project that is not yours or does not exist does.',
                'settings_file' => '<secure>/user/settings/accounts.php: the settings of the shipped implementation a deployer changes (a session\'s two limits, registration, an account\'s deletion, the sign-in limits, the search for people, the agents a person may connect); each key left out keeps the shipped value of <secure>/user-examples/settings/accounts.php.example'
            ],
            'cors' => [
                'development_mode' => 'While development_mode is on in that file, a localhost or 127.0.0.1 origin is allowed on any port',
                'config_file' => '<secure>/management/config/cors.php',
                'allowed_methods' => 'allowed_methods in that file: the methods this installation answers a cross-origin caller with',
                'refusal' => 'An origin these settings refuse is answered 403 cors.origin_not_allowed in the usual envelope, its preflight alike: the message Origin not allowed by CORS policy, and data.hint naming the file above. Nothing of the Origin header is repeated.'
            ],
            'limits' => [
                'note' => 'Every limit is the operator\'s, set in <secure>/management/config/quota.php, but the storage and an agent\'s number of changes, which the installation\'s implementation of the user interface says; its shipped .example documents each default. The defaults below are built into the engine.',
                'write_rate' => [
                    'setting' => 'write_rate: a list of windows, each {max_commands, period_seconds}; each opens at the account\'s first counted command and lasts period_seconds, then the allowance is whole again; with no window the rate is off. The default is 1,000 commands per 3,600 seconds. write_rate.wait_seconds is how long the admin panel\'s batch runner waits for a window to free before it stops and keeps the steps not run.',
                    'counts' => 'Every command but a read, per account (never per project), counted when the dispatcher admits it - after authentication and the permission check, before the command runs - whatever the command then answers. A request answered 429 is not counted. The reads are every command of the content.read and config.read categories, and listBackups, downloadExport, downloadBuild, getCommandHistory, listMembers, getProjectRoster, listProjects, getLanguageList, listSiteTemplates, listMyMemberships, listMyInvitations and listMyProposals. testApiEndpoint and getRepeatEntry change nothing and count all the same, since each has the server ask another one. The public command, help, is answered before authentication and never counts.',
                    'headers' => 'A counted command\'s answer carries RateLimit-Policy ("<period>";q=<max_commands>;w=<period_seconds>, one item per window) and RateLimit ("<period>";r=<remaining>;t=<seconds until that window frees>): the two fields of the IETF RateLimit header draft. A window is named by its period.',
                    'refusal' => '429 quota.rate_limited, from any command but a read: a window is used up. Retry-After gives the seconds until the window it names frees; data carries retry_after, resets_at (UTC, ISO 8601), window {max_commands, period_seconds} and every window as it stands.'
                ],
                'agent_changes' => [
                    'setting' => 'An agent that calls for a person spends that person\'s write rate, and stops at a number of its own when its person gave it one: how many changes it may make in all, not in a window. Its person sets it, raises it or takes it away, and the next request counts by it; nothing an agent can call changes it.',
                    'counts' => 'Each command the write rate counts weighs one change, a read none, counted in the number and in the windows together: a command that either refuses is counted in neither. What was spent is kept for 400 days after the agent\'s last change. Where the server cannot write that count, an agent that has a number is refused the change: 500 quota.agent_not_counted, nothing changed.',
                    'cost' => 'To an agent alone, the answer of a counted command holds one more member beside data, whatever the command answers: cost, {unit, spent, left, resets_in}. unit is change; spent is what this command weighed; left is what may still be spent, the least of what the number and the windows leave, or null with neither: no limit, never zero; resets_in is null while the number is the lesser, else the seconds until the window that is frees. RateLimit-Policy and RateLimit name the number first, "agent";q=<number> and "agent";r=<left>. GET /management/account/allowance answers data.agent, {budget, spent, left}, and spends nothing. A command that died was counted, and its 500 holds no cost: allowance says what was spent.',
                    'refusal' => '403 quota.agent_budget_reached, from any command but a read: the number is reached. data is {budget, spent, left}. There is no Retry-After, since waiting changes nothing: stop changing and tell the person, who alone can raise it. Reads go on. Where a window is used up too, this is the answer.'
                ],
                'file_caps' => [
                    'setting' => 'max_file_bytes.<kind>, one cap per kind of small file: page, structure (menu, footer, components, consent layer), stylesheet, translation, routes, snippet, settings (every other project file a command writes: config.php, the registries, aliases, events, layouts...). 0 turns a cap off. The stylesheet\'s cap never exceeds what the CSS parser reads back. Default caps are 2 MiB each for page and translation, 256 KiB for structure, 512 KiB each for stylesheet and snippet, 128 KiB for routes, and 1 MiB for settings.',
                    'refusal' => '413 validation.size_limit_exceeded: a file the command writes would pass its kind\'s cap and grow. Nothing is written; a file already over a lowered cap may still shrink. Files the engine derives from another (page wrappers, generated scripts, the sitemap) and uploaded media files have no cap.'
                ],
                'kept_answers' => [
                    'setting' => 'max_kept_answers: how many answers one project keeps from the sources its pages read on the server (a data resolver with a cacheTTL). The default is 2,000; 0 turns the limit off.',
                    'at_the_limit' => 'Nothing is refused: a new answer is shown as ever. Room is made for it among the answers whose time is over, the one over for the longest first; with none over, it is shown and not kept.'
                ],
                'removals' => 'A command that only removes content is refused by neither the file caps nor the storage quota, even when its re-save makes a file larger (a file stored compact, as an import keeps it, is saved indented): deleteAlias, deleteApi, deleteMedia, deleteCollectedDatum, deleteCookiePolicy, deleteInteraction, deleteKeyframes, deleteLang, deleteNode, deletePageEvent, deletePrivacyPolicy, deleteRoute, deleteStorageItem, deleteStyleRule, deleteTranslationKeys. A file a removal takes over its cap may then shrink or keep its size until it is back under. No setting changes this.',
                'storage' => [
                    'setting' => 'Whom a project\'s bytes are charged to, and how much that person may hold, is answered by the installation\'s implementation of the user interface, not by quota.php; the engine measures and asks. The shipped one charges a project to its owner, counts the projects a person owns and their personal snippets, and holds everybody to one figure: storage_bytes in <secure>/user/settings/accounts.php (0 as shipped: no limit). An installation with an implementation of its own may keep another figure for each person, or none. GET /management/account/allowance answers the caller\'s own.',
                    'refusal' => '507 quota.storage_exceeded. To somebody who may read the figures, data gives used_bytes, quota_bytes, remaining_bytes and what the write adds (incoming_bytes, with freed_bytes and net_bytes when it frees some), each with its _human text; used_by lists what each app holds, only where another app counts against the same total. To anybody else, what the write adds, with owner_scoped true when it lands in a project.',
                    'small_writes' => '507 quota.storage_exceeded: while the owner is already over the quota, a change that makes files larger is refused; one that keeps their size or shrinks them is accepted, so an owner can always clean up. The size of the change is not weighed, so a change can take an owner a few bytes over. Its data gives used_bytes, growth_bytes and quota_bytes.'
                ]
            ],
            'refusals' => 'A refused command answers with status, code, message and errors: a list, empty when there is nothing to add to the message. Each of its entries is an object. field names the parameter it is about; an entry about a file, a language or a translation key can name it in file, language or path instead. reason says why; where it is absent, the entry\'s other members do (value with expected or allowed, a length with its limit, a suggestion). A command that did only part of its work lists what failed the same way. A refusal at the account door gives each entry field, code and message. The optional data object carries command-specific information.',
            'same_moment' => 'Two commands that change one project are made one after the other: the second waits for the first, then works on what that one wrote, so each edit answered as saved is kept. A command that waited ten seconds is refused before it begins, 409 project.being_changed, with Retry-After and data.retry_after in seconds: nothing was changed, and the write rate does not count it. Send it again. One whose caller loses the right to it while it waits answers 403 auth.forbidden, with nothing changed. data.busy_with says what was still at work: change, restore, copy, or, to a restore, read. Two projects never wait for one another, and a read waits only for the few milliseconds in which a restore puts its files in place. build, exportProject, backupProject and cloneProject wait for a restore, a restore waits for them, and neither they nor the edits wait for one another: each copy is the project from before the restore or from after it. deleteBuild, clearExports, testApiEndpoint, getRepeatEntry, cleanResolverCache, clearCommandHistory, deleteProject and the member commands wait for nobody, and nobody waits for them; uploadMedia waits once its file is there. A lock the server cannot hold answers 500 server.lock_failed, nothing changed. An edit made from a page read some time ago is not held back: it is saved over what was saved since.',
            'request_body' => 'A body that cannot be read runs nothing: 400 request.malformed_body, from every command, help included, before anything is asked of who calls. errors[0] is {field: body, reason}: not_json (text that is neither whole JSON nor a form, one cut on its way included), not_whole (shorter than its Content-Length, or a form of more fields than the server reads) or not_an_object (JSON that names nothing: a number, a text, a yes or a no, a list with something in it). An empty body, {}, [] and null hold no parameter. JSON is read whatever Content-Type the request gives; a form in parts is read on a POST alone.',
            'usage' => 'Every command but help answers somebody recognized alone: a person by their session, its cookie and the Authorization header together; an agent by its own token, in that header alone (see authentication). An entry\'s method names the HTTP method to send, its endpoint the address, and its category what it is granted by. Another method is refused 405 request.method_not_allowed, and Allow names the right one; HEAD is taken where GET is.',
            'paths' => 'A server path in an answer is written the same way on every installation, whatever its folders are named and however it is reached: a file of the project relative to the project (translate/en.json), a file elsewhere in the secure folder as <secure>/…, in the public folder as <public>/…, another file of the installation relative to its top folder; a folder itself is ., <secure> or <public>.',
            'note' => 'For a command with URL parameters, use URL segments (e.g., /getStructure/menu, /validateTranslations/en, /getStyleRule/.btn-primary, /getSiteMap/text); an entry\'s example shows which form it takes. Otherwise send parameters as JSON in the request body. For file uploads, use multipart/form-data encoding. A parameter marked secret is read from the request body alone: sent in the address it is refused, 400 validation.failed (reason in_query_string).',
            'workflows' => [
                'translation_workflow' => '1) analyzeTranslations for full health check, OR 2) validateTranslations to find missing, 3) getUnusedTranslationKeys to find orphans, 4) setTranslationKeys to add/update, 5) deleteTranslationKeys to clean up.',
                'media_workflow' => '1) listMedia to see existing files with metadata, 2) uploadMedia to add new files (with optional description), 3) editMedia to rename files or update descriptions and alt text, 4) deleteMedia to remove files.',
                'style_workflow' => '1) getStyles to retrieve current CSS, 2) editStyles to update (response includes backup for rollback).',
                'css_granular_workflow' => '1) getRootVariables to see all CSS variables, 2) setRootVariables to update colors/spacing/etc, 3) listStyleRules to see all selectors, 4) getStyleRule to inspect specific rules, 5) setStyleRule to add/update rules, 6) deleteStyleRule to remove rules.',
                'animation_workflow' => '1) getKeyframes to list all animations, 2) setKeyframes to add/update animations, 3) deleteKeyframes to remove animations.',
                'session_workflow' => '1) sign in at the account door, which is no command: POST /management/account/signIn with {login, password} - the response sets the session cookie and returns the session token, 2) send BOTH on every later call: the cookie, and the token as Authorization: Bearer, 3) POST /management/account/signOut to end the session, or POST /management/account/signOutEverywhere to end every session of the account.',
                'agent_workflow' => 'With the shipped implementation, for a program a person connects: 1) POST /management/account/connectAgent with {code}, the connection code they gave you, and no credential, 2) tell them data.number: they check that their list shows the same one, and confirm, 3) ask again every few seconds with {code, request} until the answer holds data.token, 4) send Authorization: Bearer <token>, with no cookie, on every call: GET /management/account/whoAmI says who you are and how long the token lasts, GET /management/account/guide how to work here and what you may run, 5) POST /management/account/disconnect when the work is done.',
                'role_workflow' => 'There is no role-management workflow: the shipped implementation\'s roles are FIXED, so no command creates, edits or deletes one. Roles are per project - assign one when you invite somebody, change it with changeMemberRole, read your own on each project in listMyMemberships, and read what each grants in authentication.role_system.',
                'alias_workflow' => '1) listAliases to see existing redirects, 2) createAlias to add URL redirects, 3) deleteAlias to remove redirects.',
                'component_workflow' => '1) listComponents to see available reusable components, 2) getComponent?name=... to view full details with preview, 3) editStructure with type="component" to create or update, 4) findComponentUsages before deletion, 5) deleteComponent to delete a definition.',
                'sitemap_workflow' => '1) getSiteMap for JSON data with route details and coverage, 2) getSiteMap/text to generate plain text sitemap.txt for SEO crawlers.',
                'project_workflow' => '1) listProjects to see the projects you are a member of, 2) createProject to start a new one, 3) deleteProject to remove (requires confirm=true). There is no current project to set: every other project command names its target in the URL marker (/management/p/<projectId>/<command>), and every project is edited, previewed and served at /p/<projectId>/. No project is privileged - which project a production domain serves is a web-server mapping, not a command.',
                'membership_workflow' => 'With the shipped implementation: 1) get the person\'s user_id, which inviteMember takes: found by their display name at the account door (POST /management/account/findPeople, where it is offered; no command), or given by them, 2) inviteMember (admin/owner, by user_id) to offer a role, 3) the invitee reads it in listMyInvitations and answers with acceptInvitation or declineInvitation; nothing is granted until they accept, 4) manage the roster with listMembers / changeMemberRole / removeMember (cancelInvitation to withdraw an offer), 5) transferOwnership (owner-only, member target, confirm=true) to rotate the top role. leaveProject takes you out of a project yourself, and dismissNotice clears a notice.',
                'join_request_workflow' => 'With the shipped implementation. Front door (setJoinPolicy open): an outsider knocks with requestToJoin (a mandatory note, a fixed viewer ask), follows it in listMyInvitations and takes it back with withdrawRequest. Admins/owner see the ask in listMembers (direction "request") and answer with approveJoinRequest (member immediately) or denyJoinRequest {note} (a refused notice; re-request blocked until dismissNotice). Sponsor lane (any member, policy-independent): proposeMember {user_id, role, note} - the person learns NOTHING until approveJoinRequest converts it into a real invitation (by = approver, sponsored_by = you), which they answer themselves; denyJoinRequest removes it silently on their side, and leaves you a proposal_refused notice with the reason.',
                'backup_workflow' => '1) backupProject to create instant backup, 2) listBackups to see available backups with size/age info, 3) restoreBackup to restore from backup (optional pre-restore backup), 4) deleteBackup to free disk space.',
                'export_workflow' => '1) exportProject to create a shareable ZIP, which holds no PHP file: it streams, or with save=true it is stored, 2) downloadExport to download a stored ZIP, 3) importProject to import from ZIP (rebuilds PHP from JSON), 4) clearExports to clean up stored exports.'
            ]
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL') && empty($qsHelpResolverLoad)) {
    $urlSegments = $trimParametersManagement->additionalParams();
    __command_help([], $urlSegments, true)->send();
}