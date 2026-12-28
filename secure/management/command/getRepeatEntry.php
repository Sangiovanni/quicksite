<?php
/**
 * getRepeatEntry - the first entry of a list a page can repeat: its fields, each with its value
 *
 * @method GET
 * @url /management/getRepeatEntry
 * @auth required
 * @permission content.write
 *
 * What a repeat has to choose from, read before it is written: the data `from` names, as the visual
 * editor draws it with its live data (QsRepeatContext::editorEntry()), so its first entry, or the
 * one `key` names. A list in a list starts from the entry of each repeat around `nodeId`, found in
 * the page as it is stored.
 *
 * ONLY THE SOURCE THAT EXPOSES THE NAME IS RUN, by the functions a visit runs, with the same kept
 * copy and the same size limits. Nothing of the caller's own request goes to it: no cookie, no
 * session, and none of this command's parameters but `routeParams`, the values of the page's
 * address. A source that answers a signed-in visitor alone answers here as to a stranger.
 *
 * It changes nothing and is a GET, and it counts in the write rate all the same, as testApiEndpoint
 * does: each call may ask another server. It holds no project's lock while it waits for one.
 *
 * What comes back is what a repeat can place, and no more: never the source's whole answer, its
 * headers, its address or its key. A source that gives nothing says its state, and its status when
 * it refused. The names of the API and its endpoint, and the reason of a wrong setting, go to whoever
 * may read those (listApiEndpoints); anybody else has the reference, as getSiteMap gives it.
 *
 * Query: page, from — required; nodeId — the element, for a `from` that starts with `row:`;
 * key — one entry by its key; routeParams[<name>] — the values of a parameter route's address.
 *
 * @return ApiResponse 200 { state, page, from, source, count, key, fields, lists? } | 400 | 404
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/repeatRuntime.php';
require_once SECURE_FOLDER_PATH . '/src/functions/resolverRegistry.php';

/** A refusal that names the parameter it is about. */
function qs_repeat_entry_refusal(int $status, string $code, string $field, string $message): ApiResponse
{
    return ApiResponse::create($status, $code)->withMessage($message)
        ->withErrors([['field' => $field, 'reason' => $status === 404 ? 'not_found' : 'invalid']]);
}

/**
 * The repeats a reference starts from, the outermost first, taken among those around an element.
 *
 * @param array  $structure the page as it is stored
 * @param string $nodeId    the element that has the reference, or is to have it
 * @return list<array>|null null when the reference names no entry of a repeat around the element
 */
function qs_repeat_entry_chain(array $structure, string $nodeId, array $reference): ?array
{
    $around = [];
    $nodes = $structure;
    $steps = explode('.', $nodeId);
    array_pop($steps);
    foreach ($steps as $step) {
        $node = $nodes[$step] ?? null;
        if (is_string($node['repeat']['from'] ?? null) && is_string($node['repeat']['as'] ?? null)) {
            $around[] = $node['repeat'];
        }
        $nodes = $node['children'] ?? [];
    }
    $chain = [];
    while ($reference[0] !== 'resolved') {
        // The nearest repeat of that name: an inner one hides an outer one.
        do {
            $repeat = array_pop($around);
        } while ($repeat !== null && $repeat['as'] !== $reference[1]);
        $reference = $repeat === null ? null : qs_repeat_reference($repeat['from'], true);
        if ($reference === null) {
            return null;
        }
        array_unshift($chain, $repeat);
    }
    return $chain;
}

function __command_getRepeatEntry(array $params = [], array $urlParams = []): ApiResponse {
    $page = $params['page'] ?? null;
    $refusal = qs_page_name_refusal($page, 'page');
    if ($refusal !== null) {
        return $refusal;
    }
    $page = qs_page_key((string) $page);

    $from = $params['from'] ?? null;
    $reference = is_string($from) ? qs_repeat_reference($from, true) : null;
    if ($reference === null) {
        return qs_repeat_entry_refusal(400, 'validation.invalid', 'from',
            'from names a list as a repeat stores it: resolved:<name>, or row:<entry>.value/<field>.');
    }
    $repeat = ['from' => $from, 'as' => 'entry'];
    $key = $params['key'] ?? null;
    if ($key !== null) {
        if (!is_scalar($key) || is_bool($key)) {
            return qs_repeat_entry_refusal(400, 'validation.invalid', 'key', 'key is text: the key of one entry.');
        }
        $repeat['key'] = (string) $key;
    }

    $routeParams = [];
    $names = array_map(static fn(string $part): string => substr($part, 1),
        array_filter(explode('/', $page), static fn(string $part): bool => strlen($part) > 1 && $part[0] === ':'));
    $given = $params['routeParams'] ?? [];
    foreach (is_array($given) ? $given : ['' => $given] as $name => $value) {
        if (!in_array((string) $name, $names, true) || !(is_string($value) || is_int($value) || is_float($value))) {
            return qs_repeat_entry_refusal(400, 'validation.invalid', 'routeParams',
                'routeParams gives text to the parameters of the page\'s own address: '
                . ($names === [] ? 'this page has none.' : implode(', ', $names) . '.'));
        }
        $routeParams[(string) $name] = (string) $value;
    }

    $chain = [];
    if ($reference[0] !== 'resolved') {
        $nodeId = $params['nodeId'] ?? null;
        $nodeId = is_int($nodeId) || is_float($nodeId) ? (string) $nodeId : $nodeId;
        if (!is_string($nodeId) || !RegexPatterns::match('node_id', $nodeId)) {
            return qs_repeat_entry_refusal(400, 'validation.invalid', 'nodeId',
                'A list in an entry needs nodeId: the element it is for, inside the repeat that names the entry.');
        }
        $file = resolvePageJsonPath($page);
        $structure = $file === null ? null : json_decode((string) @file_get_contents($file), true);
        $chain = is_array($structure) ? qs_repeat_entry_chain($structure, $nodeId, $reference) : null;
        if ($chain === null) {
            return qs_repeat_entry_refusal(400, 'validation.invalid', 'from',
                "No repeat around node {$nodeId} names its entry {$reference[1]}.");
        }
    }
    $name = $chain === [] ? $reference[1] : qs_repeat_reference($chain[0]['from'], true)[1];

    // The one source that exposes the name. A sign-in step exposes none, and is never run here.
    $source = null;
    foreach (qs_resolvers_for_route($page) as $index => $config) {
        if (($config['kind'] ?? 'data') === 'data' && is_array($config['expose'] ?? null) && array_key_exists($name, $config['expose'])) {
            [$source, $place] = [$config, $index];
        }
    }
    if ($source === null) {
        return qs_repeat_entry_refusal(404, 'file.not_found', 'from', "Page '{$page}' exposes no data named {$name}.");
    }
    // What the source answered is told here, whatever the page would draw in its place.
    unset($source['onMiss']);

    require_once SECURE_FOLDER_PATH . '/src/classes/DataResolver.php';
    $GLOBALS['__qs_resolver_cache_statuses'] = [];
    $result = (new DataResolver())->resolveMany([$place => $source], [
        'routePath'    => $page,
        'routeParams'  => $routeParams,
        // Nothing of this request is the page's: its parameters have names a source may read (page), and its
        // cookies are the panel's host's. An empty text is no cookie; left out, the request's own would be taken.
        'query'        => [],
        'session'      => [],
        'cookieHeader' => '',
        'answerBudget' => new QsRepeatAnswerBudget(),
    ]);

    // The names of an API and its endpoint, and why a setting stops a call, are for whoever may read the APIs.
    $mayReadApis = qs_caller_may('listApiEndpoints', (string) PROJECT_NAME);
    $endpoint = $mayReadApis ? qs_api_endpoint_named((string) ($source['endpoint'] ?? '')) : null;
    $data = [
        'state'  => null,
        'page'   => $page,
        'from'   => $from,
        'source' => [
            'ref'      => (string) ($source['endpoint'] ?? ''),
            'api'      => $endpoint['apiName'] ?? null,
            'endpoint' => $endpoint === null ? null : (string) (($endpoint['name'] ?? '') ?: $endpoint['id']),
        ],
        'count'  => 0,
        'key'    => null,
        'fields' => [],
    ];

    if (!$result['ok']) {
        $error = $result['firstError'];
        $data['state'] = $error['misconfigured'] ? 'misconfigured' : 'refused';
        if (!$error['misconfigured']) {
            $data['status'] = (int) $error['status'];
        } elseif ($mayReadApis) {
            $data['reason'] = (string) $error['error'];
        }
        return qs_repeat_entry_answer($data);
    }
    if (array_key_exists($name, $result['unavailable'] ?? [])) {
        $data['state'] = 'down';
        return qs_repeat_entry_answer($data);
    }

    $drawn = new QsRepeatContext($result['exposed'], $page, true, [], true);
    foreach ($chain as $outer) {
        [$row] = $drawn->editorEntry($outer);
        $drawn->push($outer['as'], $row);
    }
    $list = $drawn->collection($repeat);
    if ($list !== null && !is_array($list) && !is_object($list)) {
        $data['state'] = 'not_a_list';
        return qs_repeat_entry_answer($data);
    }
    $data['count'] = count((array) $list);
    if ($list !== null && !(is_array($list) && array_is_list($list))) {
        // Entries by their keys, or an answer that holds its lists further in: each is named, so that nobody has to guess.
        $data['lists'] = array_values(array_map(static fn(array $field): array => ['path' => $field['path'], 'count' => $field['count']],
            array_filter(QsRepeatContext::entryFields($list), static fn(array $field): bool => $field['kind'] === 'array')));
    }
    [[$entryKey, $entry], $drawnCount] = $drawn->editorEntry($repeat);
    if ($drawnCount === 0) {
        $data['state'] = 'empty';
        return qs_repeat_entry_answer($data);
    }
    $data['state'] = ($GLOBALS['__qs_resolver_cache_statuses'][0] ?? '') === 'stale' ? 'kept' : 'ready';
    $data['key'] = $entryKey;
    $data['fields'] = QsRepeatContext::entryFields($entry);
    return qs_repeat_entry_answer($data);
}

function qs_repeat_entry_answer(array $data): ApiResponse
{
    $said = match ($data['state']) {
        'ready', 'kept' => 'One entry of ' . $data['count'] . ', ' . count($data['fields']) . ' field(s)',
        'empty'         => 'The list holds no such entry',
        'not_a_list'    => 'What this name holds is no list',
        'down'          => 'The source cannot be read right now',
        'refused'       => 'The source refused, with the status ' . $data['status'],
        'misconfigured' => 'A setting of the site keeps the source from being read',
    };
    return ApiResponse::create(200, 'operation.success')->withMessage($said)->withData($data);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    __command_getRepeatEntry($trimParametersManagement->params())->send();
}
