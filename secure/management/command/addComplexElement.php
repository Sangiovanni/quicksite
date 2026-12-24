<?php
/**
 * addComplexElement - Insert a wizard-built subtree atomically
 *
 * @method POST
 * @url /management/addComplexElement
 * @auth required
 * @permission content.write
 *
 * Body (JSON): {
 *   "kind": "form-scaffold",           // Required: which builder to dispatch to.
 *   "config": { ... },                  // Required: builder-specific config.
 *   "structType": "page",               // Required: page|component|menu|footer.
 *   "pageName": "...",                  // Required for page/component.
 *   "targetNodeId": "0.1",              // Required: where to splice (or 'root').
 *   "position": "after"                 // Optional: before|after|inside. Default 'after'.
 * }
 *
 * Pure dispatcher — looks up the builder for `kind`, has it produce
 * a single root node spec (with arbitrary nested children), validates
 * the result, then splices the WHOLE subtree into the structure JSON
 * through the one positional insert (NodeNavigator::insertAt) or the root
 * insert (NodeNavigator::insertAtRoot), as addNode does.
 *
 * After save, the emitted subtree is indistinguishable from a
 * hand-built one. The wizard is build-time only; nothing at render
 * time knows or cares an element came from here.
 *
 * A key the element names that has no text gets its builder's starting
 * text (ComplexElementBuilder::startingTexts(), startingTexts.php), in
 * every translation file the project's pages read and only where the key
 * has none: a text is never replaced. The answer's `startingTexts` lists
 * the keys written per file.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/NodeNavigator.php';
require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';
require_once SECURE_FOLDER_PATH . '/src/classes/ComplexElementBuilder.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/nodeParamPolicy.php';

require_once SECURE_FOLDER_PATH . '/src/classes/TagRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/classes/IframeSandbox.php';
require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';
require_once SECURE_FOLDER_PATH . '/src/classes/JsonToHtmlRenderer.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard
require_once SECURE_FOLDER_PATH . '/src/functions/startingTexts.php';

/**
 * The keys of a builder's config that hold a list, and how deep: 1 for a list of texts,
 * 2 for a list of objects or of rows. Every other key holds one text, number or
 * yes-or-no. A builder whose config holds another list names it here.
 */
const COMPLEX_ELEMENT_LISTS = ['items' => 2, 'options' => 2, 'fields' => 2, 'bodyRows' => 2, 'headerCells' => 1, 'defaultValues' => 1];

/**
 * The place of the first list or object that stands deeper than its key may hold, or null.
 * A builder writes what it reads as a text: a list there would be the word "Array" on the
 * page. A wizard's own state (`_wizard_*`) is never written, so it is not judged.
 *
 * @param mixed  $value  a value of the config
 * @param int    $levels how many lists may stand one in the other here
 * @param string $at     its place, as the answer names it (config.items[0].labelKey)
 */
function __addComplexElement_misplacedList($value, int $levels, string $at): ?string {
    if (!is_array($value)) return null;
    if ($levels === 0) return $at;
    foreach ($value as $key => $child) {
        if (is_string($key) && strpos($key, '_wizard_') === 0) continue;
        $found = __addComplexElement_misplacedList($child, $levels - 1, is_int($key) ? "{$at}[{$key}]" : "{$at}.{$key}");
        if ($found !== null) return $found;
    }
    return null;
}

/**
 * Lazy-load all builders under secure/src/classes/complexElements/ and
 * register them by their declared kind. Called once per command run.
 *
 * @return array<string, ComplexElementBuilder>
 */
function __addComplexElement_loadBuilders(): array {
    static $registry = null;
    if ($registry !== null) return $registry;

    $registry = [];
    $dir = SECURE_FOLDER_PATH . '/src/classes/complexElements';
    if (!is_dir($dir)) return $registry;

    foreach (glob($dir . '/*.php') as $file) {
        require_once $file;
    }
    foreach (get_declared_classes() as $cls) {
        if (is_subclass_of($cls, 'ComplexElementBuilder')) {
            try {
                $instance = new $cls();
                $kind = $instance->kind();
                if (!preg_match('/^[a-z][a-z0-9-]*$/D', $kind)) {
                    error_log("[addComplexElement] Builder $cls returned invalid kind: '$kind'");
                    continue;
                }
                if (isset($registry[$kind])) {
                    error_log("[addComplexElement] Duplicate kind '$kind' — keeping first one");
                    continue;
                }
                $registry[$kind] = $instance;
            } catch (\Throwable $e) {
                error_log("[addComplexElement] Failed to instantiate $cls: " . $e->getMessage());
            }
        }
    }
    return $registry;
}

/**
 * Recursively strip any `_wizard_*` keys from a node spec.
 * Defence-in-depth — builders should already do this on their config,
 * but we run it on the emitted subtree too.
 */
function __addComplexElement_stripWizardKeys(array $node): array {
    $out = [];
    foreach ($node as $k => $v) {
        if (is_string($k) && strpos($k, '_wizard_') === 0) continue;
        $out[$k] = is_array($v) ? __addComplexElement_stripWizardKeys($v) : $v;
    }
    return $out;
}

/**
 * Would a subtree added at this place land inside a form sent by GET?
 *
 * The nearest form above the landing place decides, by its own `method` (the
 * first one, in any letter case, as a browser reads it). A form with no method
 * of its own is left: its chain usually sends it, and a form no chain sends is
 * plain HTML, whatever it holds.
 *
 * @param mixed  $structure    the structure before the subtree is added
 * @param string $targetNodeId the node the subtree is placed against
 * @param string $position     before, after or inside
 */
function __addComplexElement_landsInGetForm($structure, string $targetNodeId, string $position): bool {
    $segments = explode('.', $targetNodeId);
    // The subtree lands in the target itself for "inside", beside it otherwise.
    if ($position !== 'inside') {
        array_pop($segments);
    }
    while ($segments !== []) {
        $node = NodeNavigator::getNode($structure, implode('.', $segments));
        if (is_array($node) && strtolower((string) ($node['tag'] ?? '')) === 'form') {
            foreach ((array) ($node['params'] ?? []) as $name => $value) {
                if (strtolower((string) $name) === 'method') {
                    return is_string($value) && strtolower(trim($value)) === 'get';
                }
            }
            return false;
        }
        array_pop($segments);
    }
    return false;
}

/**
 * Shallow validation that the builder returned a usable single root.
 * Deep validation happens at render time (renderer rejects malformed
 * nodes with an HTML comment).
 */
function __addComplexElement_validateRoot(array $node): ?string {
    if (!isset($node['tag']) && !isset($node['component']) && !isset($node['textKey'])) {
        return "Builder returned a node without 'tag', 'component', or 'textKey'";
    }
    if (isset($node['tag']) && !is_string($node['tag'])) {
        return "Builder returned a non-string 'tag'";
    }
    if (isset($node['children']) && !is_array($node['children'])) {
        return "Builder returned non-array 'children'";
    }
    return null;
}

function __command_addComplexElement(array $params = [], array $urlParams = []): ApiResponse {
    // ----- Parameter validation -----
    $required = ['kind', 'config', 'structType', 'targetNodeId'];
    $missing = [];
    foreach ($required as $f) {
        if (!isset($params[$f]) || $params[$f] === '' || $params[$f] === null) $missing[] = $f;
    }
    if (!empty($missing)) {
        // Include the keys we DID see + their types so the client can
        // diagnose body-parsing vs payload-shape vs serialisation issues
        // without needing server-log access. Cheap, doesn't leak secrets.
        $seen = [];
        foreach ($params as $k => $v) {
            $seen[$k] = is_array($v)
                ? ('array(' . count($v) . ')')
                : (is_string($v) ? ('string(' . strlen($v) . ')') : gettype($v));
        }
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required: ' . implode(', ', $missing))
            ->withErrors(array_map(fn($f) => ['field' => $f, 'reason' => 'missing'], $missing))
            ->withData(['receivedKeys' => $seen]);
    }

    // Each value of its kind, before any of them is read.
    if (!is_string($params['kind'])) {
        return qs_type_refusal('kind');
    }
    if (!is_array($params['config'])) {
        return qs_type_refusal('config', 'object');
    }
    foreach ($params['config'] as $key => $value) {
        if (strpos((string) $key, '_wizard_') === 0) continue;
        $misplaced = __addComplexElement_misplacedList($value, COMPLEX_ELEMENT_LISTS[$key] ?? 0, "config.{$key}");
        if ($misplaced !== null) {
            return qs_type_refusal($misplaced);
        }
    }

    $kind = $params['kind'];
    $config = $params['config'];
    $structType = $params['structType'];
    $pageName = $params['pageName'] ?? null;
    $targetNodeId = $params['targetNodeId'];
    $position = $params['position'] ?? 'after';

    if (!preg_match('/^[a-z][a-z0-9-]*$/D', $kind)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid kind '$kind'. Use lowercase + hyphens.");
    }
    $allowedTypes = ['menu', 'footer', 'page', 'component'];
    if (!in_array($structType, $allowedTypes, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage('Invalid structType. Must be: ' . implode(', ', $allowedTypes));
    }
    if (($structType === 'page' || $structType === 'component') && ($pageName === null || $pageName === '')) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage("pageName is required when structType is '{$structType}'")
            ->withErrors([['field' => 'pageName', 'reason' => "required for structType={$structType}"]]);
    }
    if (!in_array($position, ['before', 'after', 'inside'], true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Invalid position. Must be 'before', 'after', or 'inside'");
    }
    $isRootTarget = ($targetNodeId === 'root');
    if (!$isRootTarget && !RegexPatterns::match('node_id', $targetNodeId)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid targetNodeId format. Use dot notation like '0.2.1' or 'root'")
            ->withErrors([RegexPatterns::validationError('node_id', 'targetNodeId', $targetNodeId)]);
    }
    if ($isRootTarget) {
        $position = 'inside';
    }

    // ----- Resolve builder -----
    $registry = __addComplexElement_loadBuilders();
    if (!isset($registry[$kind])) {
        return ApiResponse::create(404, 'complex_element.unknown_kind')
            ->withMessage("Unknown complex element kind: '$kind'")
            ->withData(['availableKinds' => array_keys($registry)]);
    }
    /** @var ComplexElementBuilder $builder */
    $builder = $registry[$kind];

    // ----- Build the subtree (pure) -----
    try {
        $newNode = $builder->build($config);
    } catch (ComplexElementBuilderException $e) {
        return ApiResponse::create(400, 'complex_element.build_failed')
            ->withMessage($e->getMessage());
    } catch (\Throwable $e) {
        error_log("[addComplexElement] Builder '$kind' threw unexpectedly: " . $e->getMessage());
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Builder '$kind' failed unexpectedly. See server log.");
    }

    if (!is_array($newNode) || empty($newNode)) {
        return ApiResponse::create(500, 'complex_element.build_failed')
            ->withMessage("Builder '$kind' returned an empty or non-array node");
    }
    $newNode = __addComplexElement_stripWizardKeys($newNode);
    $err = __addComplexElement_validateRoot($newNode);
    if ($err !== null) {
        return ApiResponse::create(500, 'complex_element.build_failed')
            ->withMessage($err);
    }

    // SECURITY (the write side): walk the emitted subtree for a
    // tag the renderer and compiler would refuse. Every shipped builder pins its
    // tags to a closed world — the only two that read a tag from `config` are
    // ListElement (ul|ol) and FieldRow (ACCEPTED_TYPES), both proven live to
    // refuse anything else — so this fires on nothing today. It is here so a
    // FUTURE builder cannot become the one writer that emits an unrenderable tag
    // without noticing: the gate belongs to the splice, not to each builder.
    $badTag = qs_first_unrenderable_tag($newNode);
    if ($badTag !== null) {
        return ApiResponse::create(400, 'validation.blocked_tag')
            ->withMessage("Builder '$kind' emitted tag '{$badTag}', which is not allowed (security restriction)")
            ->withErrors([['field' => 'config', 'reason' => 'blocked_tag', 'value' => $badTag]]);
    }

    // Same arrangement for component REFERENCES: the gate
    // belongs to the splice, not to each builder, so a future builder cannot
    // become the one writer that emits an unjailable reference unnoticed.
    $badRef = qs_first_invalid_component_reference($newNode);
    if ($badRef !== null) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Builder '$kind' emitted component reference '{$badRef}', which is not allowed (security restriction)")
            ->withErrors([qs_component_reference_error('config', $badRef)]);
    }

    // ----- Load structure file -----
    if ($structType === 'page') {
        // The one page-name rule every command shares (qs_page_name_refusal()).
        $refusal = qs_page_name_refusal($pageName, 'pageName');
        if ($refusal !== null) {
            return $refusal;
        }
        $json_file = resolvePageJsonPath($pageName);
        if ($json_file === null) {
            return ApiResponse::create(404, 'route.not_found')
                ->withMessage("Page '{$pageName}' does not exist");
        }
    } elseif ($structType === 'component') {
        // The one component-name rule every command shares (qs_component_name_refusal()).
        $refusal = qs_component_name_refusal($pageName, 'pageName');
        if ($refusal !== null) {
            return $refusal;
        }
        $json_file = PROJECT_PATH . '/templates/model/json/components/' . $pageName . '.json';
    } else {
        // A menu and a footer have no name: one sent with them is not read.
        $json_file = PROJECT_PATH . '/templates/model/json/' . $structType . '.json';
        $pageName = null;
    }
    if (!file_exists($json_file)) {
        return ApiResponse::create(404, 'file.not_found')
            ->withMessage("Structure file not found");
    }
    $content = @file_get_contents($json_file);
    if ($content === false) {
        return ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage("Failed to read structure file");
    }
    $structure = json_decode($content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Invalid JSON: " . json_last_error_msg());
    }

    // ----- Verify target node -----
    if (!$isRootTarget) {
        $targetNode = NodeNavigator::getNode($structure, $targetNodeId);
        if ($targetNode === null) {
            return ApiResponse::create(404, 'node.not_found')
                ->withMessage("Target node not found at: {$targetNodeId}");
        }
    }

    // ----- A password field never lands in a form sent by GET -----
    // Such a form writes its fields in the page's address when it submits. The form tool
    // refuses to make one that holds a password field (FormScaffoldBuilder); this is the
    // same refusal for a field added to a form that is already there, which this command
    // alone sees.
    if (!$isRootTarget && FormScaffoldBuilder::holdsPasswordField($newNode)
        && __addComplexElement_landsInGetForm($structure, (string) $targetNodeId, $position)) {
        return ApiResponse::create(400, 'complex_element.build_failed')
            ->withMessage(FormScaffoldBuilder::GET_FORM_PASSWORD_ADDED);
    }

    // ----- Splice the subtree -----
    if ($isRootTarget) {
        // A list root takes the subtree as its first entry, a node root as its
        // first child (NodeNavigator::insertAtRoot, the rule every root insert shares).
        $insertResult = NodeNavigator::insertAtRoot($structure, $newNode, [], $structType === 'component');
    } else {
        // The one positional insert addNode uses: before / after / inside, the
        // subtree carried whole.
        $insertResult = NodeNavigator::insertAt($structure, (string) $targetNodeId, $newNode, $position);
    }
    if (!$insertResult['success']) {
        return ApiResponse::create(400, 'operation.failed')
            ->withMessage('Failed to insert subtree: ' . ($insertResult['error'] ?? 'unknown'));
    }

    // SECURITY: depth-check the RESULT of the subtree insert.
    if (!qs_structure_depth_ok($insertResult['structure'])) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Structure too deeply nested (max 50 levels)')
            ->withErrors([['field' => 'structure', 'reason' => 'exceeds max depth of 50']]);
    }

    // The whole structure about to be written: the builder's subtree carries
    // values taken from `config`, and the page around it is written too.
    $unsafeStructureParam = qs_structure_write_error($insertResult['structure'], $structType, $pageName);
    if ($unsafeStructureParam !== null) {
        return qs_unsafe_structure_param_response($unsafeStructureParam);
    }

    // ----- The starting texts of the keys the element names, in every translation
    // file the project's pages read, where a key has none (startingTexts.php) -----
    try {
        $startingEntries = $builder->startingTexts($config);
    } catch (\Throwable $e) {
        error_log("[addComplexElement] Builder '$kind' failed to answer its starting texts: " . $e->getMessage());
        $startingEntries = [];
    }
    $startingPlan = qs_starting_texts_plan(is_array($startingEntries) ? $startingEntries : []);

    // ----- Write back, unless a file would pass its size cap or grow while the
    // owner is over quota (qs_small_write_refusal): the structure and every
    // translation file the starting texts touch, checked together, so a refused
    // command writes nothing -----
    $jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    $sizes = [$json_file => qs_json_size($insertResult['structure'], $jsonFlags)];
    foreach ($startingPlan as $item) {
        $sizes[$item['file']] = $item['bytes'];
    }
    $refusal = qs_small_write_refusal($sizes);
    if ($refusal !== null) {
        return $refusal;
    }
    $startingWritten = qs_starting_texts_write($startingPlan);
    if (!qs_json_write(
        $json_file,
        $insertResult['structure'],
        $jsonFlags,
        LOCK_EX
    )) {
        return ApiResponse::create(500, 'server.file_write_failed')
            ->withMessage('Failed to write structure file');
    }

    $data = [
        'kind' => $kind,
        'newNodeId' => $insertResult['newNodeId'],
        'newNode' => $newNode,
        'targetNodeId' => $targetNodeId,
        'position' => $position,
        'structType' => $structType,
        'pageName' => $pageName,
        // The keys given a starting text, per translation file ('default' for default.json).
        'startingTexts' => (object) $startingWritten['written'],
    ];
    if ($startingWritten['failed'] !== []) {
        $data['startingTextsFailed'] = $startingWritten['failed'];
    }
    return ApiResponse::create(201, 'operation.success')
        ->withMessage("Complex element '$kind' inserted")
        ->withData($data);
}

// Direct HTTP dispatch.
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_addComplexElement($trimParams->params(), $trimParams->additionalParams())->send();
}
