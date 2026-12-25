<?php

// paramRoutePathToFs / paramRouteSegmentToFs live here.
// utilsManagement uses them in resolvePageJsonPath / resolvePagePhpPath.
require_once __DIR__ . '/routeHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/opcacheHygiene.php';
require_once __DIR__ . '/userInterface.php';

// qs_json_write lives in its own file so the three runtime consumers can take it
// without this whole utility drawer. One definition, required from both paths.
require_once __DIR__ . '/jsonIo.php';

/**
 * Special pages that exist as templates but are NOT managed as routes.
 * Used in addRoute (guard) and editStructure (validation bypass).
 */
const SPECIAL_PAGES = ['404', '500', '403', '401'];

/**
 * Read a request parameter that MUST be a string, coercing nothing.
 *
 * `?name[]=x` (and its JSON equivalent) delivers an ARRAY where a command expects
 * a string, and the array then reaches trim() / strtolower() / preg_match() /
 * file_exists(), each of which is typed for a string: TypeError → 500
 * across the commands. Every one of those sites
 * was in early validation, so nothing was half-written — but a 500 is the wrong
 * answer to a malformed parameter, and it is reachable before authentication on
 * the public commands.
 *
 * Returns $default (null unless overridden) when the key is absent OR present
 * with a non-string value, so the caller's existing "missing required parameter"
 * branch handles both without a second code path.
 *
 * @param array  $params  the merged parameter array
 * @param string $key     parameter name
 * @param mixed  $default returned when absent or not a string
 * @return mixed the string, or $default
 */
function qs_param_string(array $params, string $key, $default = null)
{
    return (isset($params[$key]) && is_string($params[$key])) ? $params[$key] : $default;
}

/**
 * The refusal of a value of another kind than its place's: 400 validation.invalid_type, the place in errors[0].field.
 *
 * @param string $place    as the caller wrote it: tag, params.href, filenames[2]
 * @param string $expected string, boolean, object, array or integer
 */
function qs_type_refusal(string $place, string $expected = 'string'): ApiResponse
{
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    return ApiResponse::create(400, 'validation.invalid_type')
        ->withMessage("The {$place} parameter must be " . (in_array($expected, ['string', 'boolean'], true) ? 'a ' : 'an ') . "{$expected}.")
        ->withErrors([['field' => $place, 'reason' => 'invalid_type', 'expected' => $expected]]);
}

/**
 * Why a command cannot take the values it was sent, or null when each is of its kind. Asked before any of them is read:
 * qs_param_string() reads a wrong value as an absent one, this refuses it by its name.
 *
 * @param array    $params  the parameters as received; one absent, or null, is the command's own question
 * @param string[] $texts   those that hold one text; a number is read as its digits
 * @param string[] $objects those that hold an object or a list
 * @param string[] $flags   those that say yes or no (qs_param_yes())
 */
function qs_param_type_refusal(array $params, array $texts, array $objects = [], array $flags = []): ?ApiResponse
{
    foreach ($texts as $field) {
        $value = $params[$field] ?? '';
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return qs_type_refusal($field);
        }
    }
    foreach ($objects as $field) {
        if (!is_array($params[$field] ?? [])) {
            return qs_type_refusal($field, 'object');
        }
    }
    foreach ($flags as $field) {
        if (is_array($params[$field] ?? null) || filter_var($params[$field] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
            return qs_type_refusal($field, 'boolean');
        }
    }
    return null;
}

/**
 * Whether a parameter says yes: a boolean, or the word or digit a form and the panel's console send for one ("false", "0",
 * "no", "off" and an empty text say no). $default when it is absent or null. What is neither is refused before this is
 * asked (qs_param_type_refusal(), $flags).
 */
function qs_param_yes(array $params, string $key, bool $default = false): bool
{
    return isset($params[$key]) ? filter_var($params[$key], FILTER_VALIDATE_BOOLEAN) : $default;
}

/** A parameter that counts: a whole number from 0 or its digits, $default when it is absent or null; null for any other value. */
function qs_param_count(array $params, string $key, int $default): ?int
{
    $value = $params[$key] ?? $default;
    if (is_string($value) && preg_match('/^[0-9]{1,9}$/D', $value) === 1) {
        $value = (int) $value;
    }
    // JSON has one kind of number: 5.0 is 5.
    if (is_float($value) && $value >= 0 && $value < 1e9 && floor($value) === $value) {
        $value = (int) $value;
    }
    return is_int($value) && $value >= 0 ? $value : null;
}

/** The same for values that each hold one text, number or yes-or-no (attributes, a call's arguments): the first list or object among them, refused. */
function qs_one_value_refusal(array $values, string $place): ?ApiResponse
{
    foreach ($values as $key => $value) {
        if (is_array($value)) {
            return qs_type_refusal(is_int($key) ? "{$place}[{$key}]" : "{$place}.{$key}");
        }
    }
    return null;
}


/**
 * ---------------------------------------------------------------------------
 * BUILD LOCATION — the single derivation of where a project's build lives.
 * ---------------------------------------------------------------------------
 *
 * `secure/projects/<id>/qs_build/<name>/`. OUTSIDE the project's public/, so no
 * URL reaches it: the /p/<id>/ passthrough serves out of public/ and nothing
 * else, which is what makes the boundary compose. A deny file inside public/
 * would NOT have been equivalent — /p/ serving runs through PHP, not the web
 * server's own file handling, so an .htaccess there is not consulted the way it
 * appears to be. The qs_ prefix is defensive naming, kept even though the
 * directory is already unreachable.
 *
 * The build is downloaded through `downloadBuild`, which zips on demand and
 * streams; nothing static is served and no zip is stored.
 *
 * Retention is N = 1: qs_build/ holds at most one build directory. `build`
 * refuses while one exists rather than overwriting it, so the user's deliberate
 * delete is the only thing that destroys a build.
 *
 * Every caller uses these four functions. There is no second spelling of the
 * path anywhere in the tree.
 */

/** Root that holds the single build. Does not create it. */
function qs_build_root(): string
{
    return PROJECT_PATH . DIRECTORY_SEPARATOR . 'qs_build';
}

/** Absolute path of one named build directory. */
function qs_build_path(string $buildName): string
{
    return qs_build_root() . DIRECTORY_SEPARATOR . $buildName;
}

/**
 * The name of the single existing build, or null when there is none.
 *
 * Scans rather than trusting a pointer file: the directory IS the record, so a
 * build cannot be present-but-unlisted (which is exactly how a failed build's
 * partial used to hide among the good ones).
 */
function qs_build_current(): ?string
{
    $root = qs_build_root();
    if (!is_dir($root)) {
        return null;
    }
    $entries = @scandir($root);
    if ($entries === false) {
        return null;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (is_dir($root . DIRECTORY_SEPARATOR . $entry)) {
            return $entry;
        }
    }
    return null;
}

/**
 * Is this build complete?
 *
 * `build_manifest.json` is written once the build has passed its last check,
 * and a build that is abandoned loses it before anything else is removed, so
 * its presence is the completion marker. This is the belt to
 * cleanup-on-failure's braces: if the cleanup itself fails, the survivor is
 * still identifiable as incomplete instead of passing for a good build.
 */
function qs_build_is_complete(string $buildName): bool
{
    return is_file(qs_build_path($buildName) . DIRECTORY_SEPARATOR . 'build_manifest.json');
}

/** The command that sets each kind of key a project holds (QS_PROJECT_KEY_FILES). */
const QS_KEY_KIND_COMMANDS = ['oauth' => 'setOAuthCredentials', 'api' => 'setApiKey'];

/**
 * The kinds of the project's keys this request's caller may set.
 *
 * THE ONE RULE for whatever carries the real keys or tells of a build's: a secret moves only through
 * somebody who could have entered it. `build` and `exportProject` ask it before they take
 * `include_secrets` (qs_include_secrets_refusal()); `downloadBuild` and `downloadExport` before they
 * hand over what holds keys, and `deleteBuild` before it removes it (qs_key_kinds_not_callers());
 * the lists before they tell of a build's keys.
 *
 * @return list<string> keys of QS_KEY_KIND_COMMANDS
 */
function qs_caller_key_kinds(): array
{
    if (!defined('PROJECT_NAME')) {
        return [];
    }
    require_once SECURE_FOLDER_PATH . '/src/functions/AuthManagement.php';
    $may = qs_caller_allowed(array_values(QS_KEY_KIND_COMMANDS), (string) PROJECT_NAME);
    return array_keys(array_intersect(QS_KEY_KIND_COMMANDS, $may));
}

/** May this request's caller set the project's OAuth keys? */
function qs_caller_may_set_oauth_keys(): bool
{
    return in_array('oauth', qs_caller_key_kinds(), true);
}

/** May this request's caller set the keys of the project's APIs? */
function qs_caller_may_set_api_keys(): bool
{
    return in_array('api', qs_caller_key_kinds(), true);
}

/** Of the kinds of key something holds, those this request's caller may not set: [] when it is theirs to take. */
function qs_key_kinds_not_callers(array $kinds): array
{
    return array_values(array_diff($kinds, qs_caller_key_kinds()));
}

/** Kinds of key as a sentence names them: "OAuth keys", "OAuth keys and API keys". */
function qs_key_kinds_named(array $kinds): string
{
    return implode(' and ', array_map(static fn (string $kind): string => $kind === 'oauth' ? 'OAuth keys' : 'API keys', $kinds));
}

/**
 * The PHP extensions some commands cannot do without: a class of each, by which it is found, its name, what it is
 * needed for, and the package a Debian server installs it with.
 */
const QS_NEEDED_EXTENSIONS = [
    'zip' => ['class' => 'ZipArchive', 'name' => 'ZIP', 'for' => 'to read or make an archive', 'package' => 'php-zip'],
    'dom' => ['class' => 'DOMDocument', 'name' => 'DOM', 'for' => 'to clean a drawing (SVG)', 'package' => 'php-xml'],
];

/**
 * The refusal of a command that needs a PHP extension this server has not, or null when it is there: 500
 * server.missing_extension, the extension named. Asked before anything begins, and by whoever has work for it: an
 * upload that is a drawing, a build of a project that holds one. A drawing nobody can clean here is no bad drawing.
 *
 * @param key-of<QS_NEEDED_EXTENSIONS> $extension
 */
function qs_extension_refusal(string $extension): ?ApiResponse
{
    $needed = QS_NEEDED_EXTENSIONS[$extension];
    if (class_exists($needed['class'])) {
        return null;
    }
    return ApiResponse::create(500, 'server.missing_extension')
        ->withMessage("PHP's {$needed['name']} extension is not there on this server, and this needs it {$needed['for']}: nothing was done. Whoever runs the server installs it.")
        ->withData(['extension' => $extension, 'hint' => "Install the PHP extension {$extension} ({$needed['package']} on Debian and Ubuntu), then restart PHP"]);
}

/**
 * The refusal of `include_secrets`, or null when this request's caller may ask for it. The one answer of
 * `build` and `exportProject`:
 *   - somebody who may set neither kind of key is refused, always, and told nothing of what is stored;
 *   - somebody who may set one kind is refused when the project holds build keys of the other, which the
 *     answer names (`kinds`): what is carried is never half of the project's secrets without a word;
 *   - nobody carries keys from a file that cannot be read: which kinds it holds is not known.
 */
function qs_include_secrets_refusal(string $command): ?ApiResponse
{
    $data = ['command' => $command, 'parameter' => 'include_secrets'];
    if (qs_caller_key_kinds() === []) {
        return ApiResponse::create(403, 'auth.forbidden')
            ->withMessage('Only someone who may set the project\'s OAuth keys or its API keys may include its real secrets')
            ->withData($data);
    }
    require_once SECURE_FOLDER_PATH . '/src/functions/projectKeyFiles.php';
    $unread = qs_project_keys_refusal(array_values(QS_PROJECT_KEY_FILES));
    if ($unread !== null) {
        return $unread;
    }
    $beyond = qs_key_kinds_not_callers(qs_project_build_key_kinds());
    if ($beyond === []) {
        return null;
    }
    return ApiResponse::create(403, 'auth.forbidden')
        ->withMessage('This project holds ' . qs_key_kinds_named($beyond) . ' for its builds, which you may not set: '
            . 'only someone who may set every kind of key it holds may include its real secrets')
        ->withData($data + ['kinds' => $beyond]);
}

/** The kinds of key the project holds a build key of: a real one, not the words that stand for one left out. */
function qs_project_build_key_kinds(): array
{
    require_once SECURE_FOLDER_PATH . '/src/functions/oauthProviderHelpers.php';
    require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';
    $kinds = [];
    foreach (qs_oauth_keys_read() as $sets) {
        if (($sets['build']['client_secret'] ?? null) !== null) {
            $kinds['oauth'] = true;
        }
    }
    foreach (qs_api_keys_read() ?? [] as $sets) {
        if (($sets['build']['key'] ?? null) !== null) {
            $kinds['api'] = true;
        }
    }
    return array_keys($kinds);
}

/**
 * The kinds of real key a build carries: what its manifest's `secrets_included` says, and what its own files
 * of keys hold today, since a build can be served where it was made and a key written into it by hand. A
 * manifest that does not say, or says it in another way, is read as holding every kind: a build is treated
 * as a credential until it says otherwise. Asked of a complete build; one with no manifest has nothing to
 * say, and is decided by its caller.
 *
 * @return list<string> keys of QS_KEY_KIND_COMMANDS
 */
function qs_build_secret_kinds(string $buildName): array
{
    $manifest = json_decode((string) @file_get_contents(qs_build_path($buildName) . DIRECTORY_SEPARATOR . 'build_manifest.json'), true);
    $said = is_array($manifest) ? ($manifest['secrets_included'] ?? null) : null;
    $every = array_keys(QS_KEY_KIND_COMMANDS);
    if (!is_array($said) || !is_string($manifest['secure'] ?? null) || array_filter($said, static fn ($kind): bool => !in_array($kind, $every, true)) !== []) {
        return $every;
    }
    require_once SECURE_FOLDER_PATH . '/src/functions/projectKeyFiles.php';
    $data = qs_build_path($buildName) . '/' . $manifest['secure'] . '/data';
    foreach (qs_project_key_names_in($data) as $name) {
        if (is_file("$data/$name") && qs_key_text_holds_key((string) @file_get_contents("$data/$name"))) {
            $said[] = qs_key_kind_of_name($name);
        }
    }
    return array_values(array_intersect($every, $said));
}

/**
 * The sets of an API's keys an answer tells this request's caller of: whether one is saved, and for which
 * server. Both to whoever may set the keys; to anybody else the preview's alone, which says why a page of
 * the project answers an error here. What a build carries is not theirs to know.
 *
 * @return list<string>
 */
function qs_caller_api_key_sets(): array
{
    return qs_caller_may_set_api_keys() ? ['preview', 'build'] : ['preview'];
}

/**
 * Export array with proper formatting for nested routes.
 * Forces all keys to strings — PHP auto-casts numeric string keys to int.
 */
function varExportNested(array $array, int $indent = 0): string {
    if (empty($array)) {
        return '[]';
    }

    $isAssoc = array_keys($array) !== range(0, count($array) - 1);

    if (!$isAssoc) {
        // Simple indexed array - shouldn't happen for routes but handle it
        return var_export($array, true);
    }

    $spaces = str_repeat('    ', $indent);
    $innerSpaces = str_repeat('    ', $indent + 1);

    $lines = ["["];
    foreach ($array as $key => $value) {
        // Force string keys — PHP auto-casts numeric strings to int in arrays
        $exportedKey = var_export((string) $key, true);
        $exportedValue = is_array($value) ? varExportNested($value, $indent + 1) : var_export($value, true);
        $lines[] = "{$innerSpaces}{$exportedKey} => {$exportedValue},";
    }
    $lines[] = "{$spaces}]";

    return implode("\n", $lines);
}

/**
 * Generate page template content for a new route
 * 
 * @param string $route The route name
 * @return string The complete PHP page template content
 */
function generate_page_template(string $route): string {
    // Emit a route-agnostic bootstrap. Pulling page +
    // routeParams from TrimParameters at request time means the same
    // template works for static AND param routes:
    //   - static route 'home' → routePath() === 'home', routeParams() === []
    //   - param  route 'test/:slug' → routePath() === 'test/:slug',
    //                                routeParams() === ['slug' => 'red-vase']
    //
    // Page title key uses the route LITERAL ('page.titles.test/:slug')
    // so authors can localise per-pattern. A page with no title in the
    // language served gets a readable one from the shell (qs_page_title()),
    // whatever shape its template has.
    return <<<'PHP'
<?php

require_once SECURE_FOLDER_PATH . '/src/classes/TrimParameters.php';
$trimParameters = new TrimParameters();
require_once SECURE_FOLDER_PATH . '/src/classes/Translator.php';
$translator = new Translator($trimParameters->lang());
$lang = $trimParameters->lang();

require_once SECURE_FOLDER_PATH . '/src/classes/JsonToHtmlRenderer.php';
$renderer = new JsonToHtmlRenderer($translator, [
    'lang'        => $lang,
    'page'        => $trimParameters->routePath(),
    'routeParams' => $trimParameters->routeParams(),
]);

$content = $renderer->renderPage($trimParameters->routePath());

require_once SECURE_FOLDER_PATH . '/src/classes/PageManagement.php';

// Page title — lookup uses the route PATTERN ('page.titles.test/:slug').
// A page with none shows the last segment of its address (qs_page_title()).
$pageTitle = $translator->translate('page.titles.' . $trimParameters->routePath());

$page = new PageManagement($pageTitle, $content, $lang);
$page->render();

PHP;
}

/**
 * A new page's structure: empty. The editor shows its empty-structure placeholder, so an
 * author can tell a page nobody has built yet from one they emptied, and a page holds only
 * what its author put there. Every creator of a page's structure — addRoute (the page and a
 * parent it creates), createProject (the home page) and the policy pages' parents — takes it
 * from here.
 *
 * @param string $route_name The route name
 * @return string JSON content for the page
 */
function generate_page_json(string $route_name): string {
    return json_encode([], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
}


function validateStructureDepth($node, $depth = 0, $maxDepth = 50): bool {
    if ($depth > $maxDepth) {
        return false;
    }
    
    if (!is_array($node)) {
        return true;
    }
    
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $child) {
            if (!validateStructureDepth($child, $depth + 1, $maxDepth)) {
                return false;
            }
        }
    }
    
    return true;
}

/**
 * Depth-check a WHOLE structure — the list-of-nodes shape and the single-node
 * (component) shape — in one call. Wraps validateStructureDepth with exactly the
 * branching editStructure.php does inline, so the other writers get the same rule
 * without copying it nine times.
 *
 * Call it on the RESULT of an insert, never on the request: each request adds one
 * level, so a request-side check sees nothing and the page still walks past the
 * limit one call at a time (254 × addNode(position=inside) would each return 200,
 * and the page would then exceed JSON's own 512-level read bound and become
 * unreadable by anything).
 *
 * Deliberately NOT applied to purely-removing writers (deleteNode): the check is
 * on the result, so guarding a shrink operation would make an already-too-deep
 * page impossible to repair by deleting from it.
 *
 * @param mixed $structure decoded structure (list of nodes, or one node)
 * @param int   $maxDepth  same default as editStructure
 * @return bool true when within the limit
 */
function qs_structure_depth_ok($structure, int $maxDepth = 50): bool {
    if (!is_array($structure)) {
        return true;
    }
    if (isset($structure[0]) || empty($structure)) {
        foreach ($structure as $node) {
            if (!validateStructureDepth($node, 0, $maxDepth)) {
                return false;
            }
        }
        return true;
    }
    return validateStructureDepth($structure, 0, $maxDepth);
}

// TagRegistry is the single source of truth for tag policy (CLAUDE.md: never
// define tag lists anywhere else). Required explicitly rather than relied on
// transitively, so qs_first_unrenderable_tag() works from any caller.
require_once SECURE_FOLDER_PATH . '/src/classes/TagRegistry.php';
// componentPolicy is the same arrangement for component REFERENCES, which the
// tag walker below never inspects.
require_once SECURE_FOLDER_PATH . '/src/functions/componentPolicy.php';

/**
 * Walk a WHOLE structure and return the first tag the render/compile layers would
 * refuse, or null when every tag is renderable. Handles both stored shapes — the
 * list-of-nodes (page/menu/footer) and the single-node (component) — with the same
 * branching qs_structure_depth_ok uses.
 *
 * TagRegistry::isRenderable is the shared policy: well-formed name, NOT blocked,
 * and on the allowlist. The renderer (JsonToHtmlRenderer) and the compiler
 * (JsonToPhpCompiler) both enforce it, so a non-renderable tag can never be SERVED
 * — it renders as an HTML comment and compiles to nothing. This helper is the
 * WRITE-side twin of that gate: belt-and-braces, so stored JSON stays clean and the
 * author gets an immediate error instead of a node that silently never appears.
 *
 * Use it on whatever a writer is about to persist. Note the distinction that
 * decides whether a given writer wants it at all:
 *   - a writer that takes a tag/structure FROM THE REQUEST can INTRODUCE a bad tag,
 *     and a gate there PREVENTS;
 *   - a writer that only copies or moves tags already in the store (moveNode,
 *     duplicateNode, insertSnippet) can only PROPAGATE one, and a gate there
 *     QUARANTINES — it would refuse to move or duplicate pre-existing content,
 *     which is a behaviour change, not a hardening.
 *
 * @param mixed $structure decoded structure (list of nodes, or one node)
 * @return string|null the offending tag, or null when all tags are renderable
 */
function qs_first_unrenderable_tag($structure): ?string {
    if (!is_array($structure)) {
        return null;
    }
    if (isset($structure[0]) || empty($structure)) {
        foreach ($structure as $node) {
            $bad = qs_first_unrenderable_tag_node($node);
            if ($bad !== null) {
                return $bad;
            }
        }
        return null;
    }
    return qs_first_unrenderable_tag_node($structure);
}

/**
 * Single-node recursion behind qs_first_unrenderable_tag().
 *
 * @param mixed $node
 * @return string|null
 */
function qs_first_unrenderable_tag_node($node): ?string {
    if (!is_array($node)) {
        return null;
    }
    if (isset($node['tag']) && is_string($node['tag']) && !TagRegistry::isRenderable($node['tag'])) {
        return $node['tag'];
    }
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $child) {
            $bad = qs_first_unrenderable_tag_node($child);
            if ($bad !== null) {
                return $bad;
            }
        }
    }
    return null;
}

/**
 * Walk a WHOLE structure and return the first component REFERENCE the render and
 * compile layers would refuse, or null when every reference is legal.
 *
 * The write-side twin of the jail in qs_resolve_component_path(), and the exact
 * mirror of qs_first_unrenderable_tag() above: same two stored shapes, same
 * recursion, same belt-and-braces intent. Without it nothing inspects
 * `component` on write at all — the tag walker looks at `tag`, the param policy
 * looks at `params` — so a reference would reach the readers unexamined and `../`
 * would walk out of the components directory.
 *
 * The READ side is the load-bearing gate, because existing projects already hold
 * references nothing ever checked and only the resolver protects a render or a
 * build made from them. This gate exists so an author who writes a bad reference
 * is told immediately instead of getting a node that silently never appears.
 *
 * Same caller distinction as the tag walker: use it on a writer that takes a
 * structure FROM THE REQUEST (which can INTRODUCE a bad reference), not on one
 * that only moves or copies what is already stored (which would QUARANTINE
 * pre-existing content rather than harden anything).
 *
 * @param mixed $structure decoded structure (list of nodes, or one node)
 * @return string|null the offending reference, or null when all are legal
 */
function qs_first_invalid_component_reference($structure): ?string {
    if (!is_array($structure)) {
        return null;
    }
    if (isset($structure[0]) || empty($structure)) {
        foreach ($structure as $node) {
            $bad = qs_first_invalid_component_reference_node($node);
            if ($bad !== null) {
                return $bad;
            }
        }
        return null;
    }
    return qs_first_invalid_component_reference_node($structure);
}

/**
 * Single-node recursion behind qs_first_invalid_component_reference().
 *
 * @param mixed $node
 * @return string|null
 */
function qs_first_invalid_component_reference_node($node): ?string {
    if (!is_array($node)) {
        return null;
    }
    if (array_key_exists('component', $node) && !qs_is_valid_component_reference($node['component'])) {
        // A non-string reference is reported by type, not by casting it: an
        // array used to reach a path concatenation as the string "Array".
        return is_string($node['component']) ? $node['component'] : gettype($node['component']);
    }
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $child) {
            $bad = qs_first_invalid_component_reference_node($child);
            if ($bad !== null) {
                return $bad;
            }
        }
    }
    return null;
}

/**
 * Validate nested object/array depth (for translations, configs, etc.)
 * Unlike validateStructureDepth which checks 'children' arrays,
 * this checks ALL nested arrays/objects recursively
 * 
 * @param mixed $data The data to validate
 * @param int $depth Current recursion depth
 * @param int $maxDepth Maximum allowed depth (default 20)
 * @return bool True if depth is valid, false if exceeds limit
 */
function validateNestedDepth($data, $depth = 0, $maxDepth = 20): bool {
    if ($depth > $maxDepth) {
        return false;
    }
    
    if (!is_array($data)) {
        return true;
    }
    
    // Check depth of ALL nested values
    foreach ($data as $value) {
        if (is_array($value)) {
            if (!validateNestedDepth($value, $depth + 1, $maxDepth)) {
                return false;
            }
        }
    }
    
    return true;
}


function countNodes($structure): int {
    if (!is_array($structure)) {
        return 0;
    }
    
    $count = 1;
    
    if (isset($structure['children']) && is_array($structure['children'])) {
        foreach ($structure['children'] as $child) {
            $count += countNodes($child);
        }
    }
    
    return $count;
}

/**
 * Load and parse a JSON structure file with error handling
 * 
 * @param string $filePath Path to the JSON file
 * @return array|null Parsed array on success, null on failure
 */
function loadJsonStructure(string $filePath): ?array {
    if (!file_exists($filePath)) {
        return null;
    }
    
    $json = file_get_contents($filePath);
    if ($json === false) {
        return null;
    }
    
    $structure = json_decode($json, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return null;
    }
    
    return $structure;
}

/**
 * Resolve page PHP file path using folder structure convention
 * Convention: ALL pages use folder structure - route/route.php
 * Falls back to flat route.php for backward compatibility
 * 
 * @param string $routePath Route path (e.g., 'home', 'guides/getting-started')
 * @param string|null $projectPath Optional project path, defaults to PROJECT_PATH constant
 * @return string|null Full path to PHP file, or null if not found
 */
function resolvePagePhpPath(string $routePath, ?string $projectPath = null): ?string {
    if (!routePathIsSafe($routePath)) return null;
    $projectPath = $projectPath ?? PROJECT_PATH;
    $basePath = $projectPath . '/templates/pages';

    $routePath = trim($routePath, '/');
    // Same `:slug` → `__slug` sanitisation as resolvePageJsonPath.
    $fsPath = paramRoutePathToFs($routePath);
    $segments = explode('/', $fsPath);
    $leafName = end($segments);

    // Try folder structure first: path/name/name.php
    $folderPath = $basePath . '/' . $fsPath . '/' . $leafName . '.php';
    if (file_exists($folderPath)) {
        return $folderPath;
    }

    // Fallback to flat structure: path/name.php
    $flatPath = $basePath . '/' . $fsPath . '.php';
    if (file_exists($flatPath)) {
        return $flatPath;
    }

    return null;
}

/**
 * Get the target path for a NEW page (always uses folder structure)
 * 
 * @param string $routePath Route path (e.g., 'home', 'guides/getting-started')
 * @param string $extension File extension ('json' or 'php')
 * @param string|null $projectPath Optional project path
 * @return string|null Full path where the file should be created, or null if the
 *                     route is unsafe (contains '..').
 */
function getNewPagePath(string $routePath, string $extension, ?string $projectPath = null): ?string {
    if (!routePathIsSafe($routePath)) return null;
    $projectPath = $projectPath ?? PROJECT_PATH;
    $basePath = ($extension === 'json') 
        ? $projectPath . '/templates/model/json/pages'
        : $projectPath . '/templates/pages';
    
    $routePath = trim($routePath, '/');
    $segments = explode('/', $routePath);
    $leafName = end($segments);
    
    // Always use folder structure: path/name/name.ext
    return $basePath . '/' . $routePath . '/' . $leafName . '.' . $extension;
}

/**
 * Recursively scan all page JSON files in the pages directory
 * Handles both folder structure (route/route.json) and flat structure (route.json)
 * 
 * @param string|null $projectPath Optional project path, defaults to PROJECT_PATH constant
 * @return array Array of ['path' => absolute path, 'route' => route path]
 */
function scanAllPageJsonFiles(?string $projectPath = null): array {
    $projectPath = $projectPath ?? PROJECT_PATH;
    $pagesDir = $projectPath . '/templates/model/json/pages';
    $results = [];
    
    if (!is_dir($pagesDir)) {
        return $results;
    }
    
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($pagesDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'json') {
            $fullPath = $file->getPathname();
            $relativePath = str_replace($pagesDir . DIRECTORY_SEPARATOR, '', $fullPath);
            $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
            
            // Extract route from path
            // For folder structure: guides/getting-started/getting-started.json → guides/getting-started
            // For flat structure: home.json → home
            $route = preg_replace('/\.json$/D', '', $relativePath);

            // If folder structure, the last segment is duplicated: guides/getting-started/getting-started
            // Remove the duplicate leaf
            $segments = explode('/', $route);
            if (count($segments) >= 2) {
                $lastTwo = array_slice($segments, -2);
                if ($lastTwo[0] === $lastTwo[1]) {
                    array_pop($segments);
                    $route = implode('/', $segments);
                }
            }

            // Reverse the `:slug` → `__slug` sanitisation so the
            // route identity returned matches what's in routes.php (and what
            // the admin UI / URL pattern expect). E.g., disk 'test/__slug'
            // becomes route 'test/:slug'.
            $route = fsRoutePathToParam($route);

            $results[] = [
                'path' => $fullPath,
                'route' => $route,
                'filename' => $file->getFilename()
            ];
        }
    }
    
    return $results;
}

/**
 * Flatten nested routes array to flat list of route paths
 * e.g., ['home' => [], 'guides' => ['getting-started' => []]] 
 *       → ['home', 'guides', 'guides/getting-started']
 * 
 * @param array $routes Nested routes array
 * @param string $prefix Current path prefix
 * @return array Flat list of route paths
 */
function flattenRoutes(array $routes, string $prefix = ''): array {
    $result = [];
    
    foreach ($routes as $name => $children) {
        // A route named with digits only is an integer key once PHP has it: a path is always text.
        $path = $prefix === '' ? (string) $name : $prefix . '/' . $name;
        $result[] = $path;
        
        if (is_array($children) && !empty($children)) {
            $result = array_merge($result, flattenRoutes($children, $path));
        }
    }
    
    return $result;
}

/**
 * Every page of the bound project a resolver can run for, by the name its resolver is kept under: its
 * routes, each by its whole path, and the special pages. A resolver left for another name, as an archive or
 * a hand may leave one, runs for no page.
 *
 * @return list<string>
 */
function qs_project_pages(): array {
    return [...flattenRoutes(ROUTES), ...SPECIAL_PAGES];
}

/**
 * Check if a route path exists in nested routes structure
 * 
 * @param string $routePath Route path to check (e.g., 'guides/getting-started')
 * @param array $routes Nested routes array
 * @return bool True if route exists
 */
function routeExists(string $routePath, array $routes): bool {
    // The callback is not optional. A bare array_filter() drops every FALSY
    // value, and the string '0' is falsy in PHP — so a route segment literally
    // named '0' vanished from the path and routeExists('home/0') answered true
    // for a page that does not exist. Only empty segments may be dropped.
    $segments = array_filter(explode('/', trim($routePath, '/')), fn($s) => $s !== '');
    $current = $routes;
    
    foreach ($segments as $segment) {
        if (!isset($current[$segment])) {
            return false;
        }
        $current = $current[$segment];
    }

    return true;
}

/**
 * Why a command cannot take $name as the name of one of the project's pages, as the refusal it
 * sends, or null when it can.
 *
 * A page is named by its route path: 'home', 'guides/installation', 'products/:slug'. Every
 * command that checks a page name asks this, so a page one command opens is a page the others
 * open too; the visual editor works on one page through several of them. The answers, in order:
 *
 *   400 validation.invalid_type    not a string (a number is read as one: the page '404')
 *   400 validation.invalid_length  more than 200 bytes
 *   400 validation.invalid_format  a '..', a backslash or a NUL byte (reason path_traversal_attempt),
 *                                  or a segment that is neither letters, digits, hyphens and
 *                                  underscores nor ':' and a parameter name — the shape
 *                                  paramRoutePathToFs() maps to the page's folder on disk
 *   404 route.not_found            neither a route of the project nor one of SPECIAL_PAGES
 *
 * Whether the page's structure file exists is the caller's next question (resolvePageJsonPath()).
 *
 * @param mixed  $name  the page name as received
 * @param string $field the parameter the refusal names
 */
function qs_page_name_refusal($name, string $field = 'name'): ?ApiResponse
{
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';

    if (is_int($name) || is_float($name)) {
        $name = (string) $name;
    }
    if (!is_string($name)) {
        return ApiResponse::create(400, 'validation.invalid_type')
            ->withMessage("The {$field} parameter must be a string.")
            ->withErrors([['field' => $field, 'reason' => 'invalid_type', 'expected' => 'string']]);
    }

    $shape = qs_page_name_shape_error($name, $field);
    if ($shape !== null) {
        return ApiResponse::create(400, $shape['code'])
            ->withMessage($shape['message'])
            ->withErrors([$shape['error']]);
    }
    if (!routeExists($name, ROUTES) && !in_array($name, SPECIAL_PAGES, true)) {
        return ApiResponse::create(404, 'route.not_found')
            ->withMessage("Page '{$name}' does not exist")
            ->withData(['available_routes' => flattenRoutes(ROUTES), 'special_pages' => SPECIAL_PAGES]);
    }
    return null;
}

/**
 * A page's name as what is kept under one is found by: its parts with one slash between two and none around. A name with a
 * slash too many opens its page (qs_page_name_refusal() takes it), so a command that writes under a name writes under this.
 */
function qs_page_key(string $name): string
{
    return implode('/', array_filter(explode('/', $name), static fn(string $part): bool => $part !== ''));
}

/**
 * What the shape of a page's name breaks, whether or not the project has the page, or null.
 *
 * THE ONE RULE OF THE SHAPE: qs_page_name_refusal() asks it for every command that opens a page,
 * and an import for each route and page an archive brings (importNameRefusal()), so an archive
 * brings no name the commands would refuse.
 *
 * @param string $field the parameter the answer names
 * @return array{code:string, message:string, error:array}|null
 */
function qs_page_name_shape_error(string $name, string $field = 'name'): ?array
{
    require_once SECURE_FOLDER_PATH . '/src/classes/RegexPatterns.php';

    if (strlen($name) > 200) {
        return ['code' => 'validation.invalid_length',
            'message' => "The {$field} parameter must not exceed 200 characters.",
            'error' => ['field' => $field, 'value' => $name, 'max_length' => 200]];
    }
    if (strpos($name, '..') !== false || strpos($name, '\\') !== false || strpos($name, "\0") !== false) {
        return ['code' => 'validation.invalid_format',
            'message' => 'Name contains invalid path characters',
            'error' => ['field' => $field, 'reason' => 'path_traversal_attempt']];
    }
    foreach (array_filter(explode('/', $name), fn($s) => $s !== '') as $segment) {
        if (!RegexPatterns::match('identifier_alphanum', $segment)
            && preg_match('/^:[a-zA-Z_][a-zA-Z0-9_]*$/D', $segment) !== 1) {
            return ['code' => 'validation.invalid_format',
                'message' => "Invalid segment '{$segment}'. Each segment of a page name is letters, digits, hyphens and underscores, or ':' and a parameter name (products/:slug)",
                'error' => [
                    'field' => $field,
                    'value' => $segment,
                    'expected' => 'letters, digits, hyphens and underscores; or ":" then a letter or underscore, then letters, digits or underscores',
                ]];
        }
    }
    return null;
}

/**
 * Why a command cannot take $name as the name of one of the project's components, as the refusal
 * it sends, or null when it can.
 *
 * A component is named by the rule a page places one with (qs_is_valid_component_reference()): a
 * letter, then letters, digits, hyphens and underscores, up to 64 characters. One name, never a
 * path, so the file it names is always in the project's own components folder. Every command that
 * builds a component's file from a name it was given asks this, so a component one command saves
 * is a component every other command opens and a page can place. The answers, in order:
 *
 *   400 validation.invalid_format  a '..', a slash, a backslash or a NUL byte (reason
 *                                  path_traversal_attempt), or a name outside the rule (reason
 *                                  invalid_component_reference)
 *
 * Whether the component's file exists is the caller's next question.
 *
 * @param mixed  $name  the component name as received
 * @param string $field the parameter the refusal names
 */
function qs_component_name_refusal($name, string $field = 'name'): ?ApiResponse
{
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';

    if (is_string($name) && (strpos($name, '..') !== false || strpbrk($name, "/\\\0") !== false)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Name contains invalid path characters')
            ->withErrors([['field' => $field, 'reason' => 'path_traversal_attempt']]);
    }
    if (!qs_is_valid_component_reference($name)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage('Invalid component name. ' . RegexPatterns::getDescription('component_name'))
            ->withErrors([qs_component_reference_error($field, $name)]);
    }
    return null;
}

/**
 * Whether a text value is written as is: a `__RAW__` value, which the renderer and the compiler show
 * verbatim, never a translation key. A command that copies nodes keeps such a value as it is, with
 * no key and no translation: a key made for it would show the key's name, not the text.
 */
function qs_is_literal_text($value): bool
{
    return is_string($value) && strncmp($value, '__RAW__', 7) === 0;
}
/**
 * Validate that params array does not contain reserved data-qs-* attributes
 * 
 * These attributes are auto-generated by QuickSite and must not be set manually:
 * - data-qs-node: Node identifier for Visual Editor
 * - data-qs-struct: Structure type indicator
 * - data-qs-*: Any other QuickSite internal attribute
 * 
 * @param array $params Associative array of HTML attributes
 * @return string|null The first reserved attribute found, or null if all valid
 */
function findReservedQsParam(array $params): ?string {
    foreach (array_keys($params) as $key) {
        if (is_string($key) && str_starts_with(strtolower($key), 'data-qs-')) {
            return $key;
        }
    }
    return null;
}

/**
 * Recursively check a structure tree for reserved data-qs-* attributes in params
 * 
 * @param mixed $node Node to validate (can be array structure or scalar)
 * @param int $depth Current recursion depth
 * @param int $maxDepth Maximum recursion depth to prevent infinite loops
 * @return array|null ['key' => string, 'path' => string] if found, null if valid
 */
function findReservedQsParamInStructure($node, int $depth = 0, int $maxDepth = 50, string $path = 'root'): ?array {
    if ($depth > $maxDepth || !is_array($node)) {
        return null;
    }
    
    // Check params in current node
    if (isset($node['params']) && is_array($node['params'])) {
        $reserved = findReservedQsParam($node['params']);
        if ($reserved !== null) {
            return ['key' => $reserved, 'path' => $path];
        }
    }
    
    // Recursively check children
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $index => $child) {
            $childPath = $path . '.children[' . $index . ']';
            $result = findReservedQsParamInStructure($child, $depth + 1, $maxDepth, $childPath);
            if ($result !== null) {
                return $result;
            }
        }
    }
    
    return null;
}

/**
 * Human-readable size, matching the formatting used across the panel.
 *
 * Lives here rather than beside any one caller: it started in spaceUsage.php,
 * gained a second caller in uploadLimits.php, and a second copy is exactly how
 * the three formatBytes() duplicates elsewhere in the tree happened. Those were
 * collapsed onto this function — deleteProject, listProjects and
 * public/admin/api/index.php now all call it. ⚠ THIS IS THE ONLY ONE. A new
 * local copy is how the last three started.
 */
function qs_format_size(int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $n = (float)$bytes;
    while ($n >= 1024 && $i < count($units) - 1) {
        $n /= 1024;
        $i++;
    }
    if ($i === 0) {
        return $bytes . ' B';
    }
    // Trailing zeros are dropped: a LIMIT reads badly as "2.00 MB" and a user
    // reasonably wonders what the hundredths are hiding. Significant digits are
    // kept — 1.25 MB stays 1.25 MB, only 2.00 and 1.50 lose what they were not
    // saying anything with.
    $text = number_format($n, $n >= 100 ? 0 : ($n >= 10 ? 1 : 2), '.', '');
    if (strpos($text, '.') !== false) {
        $text = rtrim(rtrim($text, '0'), '.');
    }
    return $text . ' ' . $units[$i];
}

/**
 * Take a project's config lock: `config.php.lock` beside it, held exclusively.
 * Every writer of a project's config.php takes it, through qs_config_mutate() or,
 * when it holds the lock across other work, itself; it lets go with
 * qs_config_unlock().
 *
 * The lock file is kept: no writer removes it. A writer that removed it after
 * letting go would leave one waiting on it holding a file no longer at its path,
 * while a third opened a new file there and locked it at once: on Linux two
 * writers would hold the config and one write would be lost; on Windows, where a
 * file removed while held cannot be opened again until it is let go, the third
 * would be refused. An empty file beside config.php is what it costs; an export,
 * a backup and a build name the files they carry, and leave it.
 *
 * @param string      $configPath Absolute path to the project's config.php
 * @param string|null $failure    OUT: 'lock_open_failed' when the lock file
 *                                cannot be opened or made, 'lock_failed' when it
 *                                cannot be locked (qs_config_lock_refused())
 * @return resource|null the open, locked handle, or null
 */
function qs_config_lock(string $configPath, ?string &$failure = null)
{
    return qs_project_file_lock($configPath, $failure);
}

/**
 * Take a persistent sidecar lock for a project file; keep the handle until all writes end.
 * A link at the lock's name is refused: opening it would make or lock a file elsewhere.
 */
function qs_project_file_lock(string $path, ?string &$failure = null)
{
    $failure = null;
    $handle = is_link($path . '.lock') ? false : @fopen($path . '.lock', 'c');
    if ($handle === false) {
        $failure = 'lock_open_failed';
        return null;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        $failure = 'lock_failed';
        return null;
    }
    return $handle;
}

/** Let go of a config lock qs_config_lock() took. The lock file stays. */
function qs_config_unlock($handle): void
{
    flock($handle, LOCK_UN);
    fclose($handle);
}

/** The answer of a command whose config lock could not be taken: $failure is qs_config_lock()'s. */
function qs_config_lock_refused(string $failure): ApiResponse
{
    return ApiResponse::create(500, 'server.internal_error')
        ->withMessage($failure === 'lock_open_failed' ? 'Failed to create config lock file' : 'Failed to acquire config lock');
}

/**
 * Replace an included PHP file whole. Readers take no lock and can open the
 * old file or the new file while the temporary file beside it is flushed and
 * renamed. A partial temporary write leaves the destination alone.
 *
 * The caller serializes writers from the first read through any rollback,
 * or writes into a new project that requests cannot name yet. The fixed
 * temporary name also lets the next writer replace a file left by a crash.
 * What stands at that name is removed, never written through: a link there
 * would send the text to another file.
 *
 * When the system refuses a rename (Windows can do this while a reader holds
 * the destination open), write in place under the same lock and log the fallback.
 *
 * $mode: the permissions the file must have whatever its destination's are, for a
 * file of secrets (projectKeyFiles.php). Left out, the replacement keeps the destination's.
 */
function qs_write_php_file_atomically(string $path, #[\SensitiveParameter] string $content, ?int $mode = null): bool
{
    $logWriter = basename($path) === 'config.php' ? 'qs_config_write' : __FUNCTION__;
    $tmp = $path . '.tmp';
    // The destination's permissions, or the ones asked for, which its replacement takes before its text:
    // nobody reads the temporary file who could not read the destination. Not on Windows, where the one
    // permission is read-only: a rename over such a file is refused, and a temporary file marked so could
    // not be removed, which would stop every later write.
    clearstatcache(true, $path);
    $mode = PHP_OS_FAMILY === 'Windows' ? false : $mode ?? (is_link($path) ? false : @fileperms($path));
    @unlink($tmp);
    $whole = false;
    $handle = @fopen($tmp, 'xb');
    if ($handle !== false) {
        if ($mode !== false) {
            @chmod($tmp, $mode & 07777);
        }
        $whole = @fwrite($handle, $content) === strlen($content) && @fflush($handle);
        // To the disk before the rename, so a power cut leaves the old file or the
        // new one; a file system that cannot sync still renames whole for readers.
        @fsync($handle);
        fclose($handle);
    }
    if (!$whole) {
        @unlink($tmp);
        return false;
    }

    if (@rename($tmp, $path)) {
        $ok = true;
    } else {
        $why = (string) (error_get_last()['message'] ?? '');
        $why = ($at = strrpos($why, '): ')) !== false ? substr($why, $at + 3) : 'refused';
        @unlink($tmp);
        $ok = !is_link($path) && @file_put_contents($path, $content, LOCK_EX) === strlen($content);
        error_log($logWriter . ': ' . basename(dirname($path)) . '/' . basename($path) . ' could not be replaced by a rename ('
            . $why . '): written in place' . ($ok ? '' : ', and that write failed too'));
    }
    qs_opcache_invalidate($path);
    clearstatcache(true, $path);
    return $ok;
}

/** The response when a command could not take the route file lock. */
function qs_routes_lock_refused(): ApiResponse
{
    return ApiResponse::create(500, 'server.internal_error')
        ->withMessage('Failed to acquire routes lock');
}

/** Write the whole config while holding its lock, or while creating a new project. */
function qs_config_write(string $configPath, string $content): bool
{
    return qs_write_php_file_atomically($configPath, $content);
}

/**
 * Read a project's config.php under its lock (qs_config_lock()), let a callback
 * patch it, and write it back (qs_config_write()).
 *
 * The same eight steps every writer needs — lock, invalidate, re-read FRESH (the
 * `CONFIG` constant is the request's stale snapshot), patch, `var_export`, write,
 * unlock, invalidate again. `addLang`, `deleteLang` and `setDefaultLang` take the
 * lock themselves (qs_config_lock(), qs_config_unlock()): they hold it across
 * other work (the words carried as the language count crosses two, a word file's
 * removal or rename) and cannot be folded in without restructuring what runs
 * inside the critical section. Every other writer uses this.
 *
 * `var_export` is what makes the write safe: a config value ends up as PHP
 * source in an array literal, so anything a caller stores must be re-parsable
 * rather than interpolated. Callers still validate their VALUES — this
 * guarantees the file's syntax, not the sense of what is in it.
 *
 * The callback receives the fresh config by reference and returns true to
 * commit, false to abandon (lock released, file untouched).
 *
 * @param string   $configPath Absolute path to the project's config.php
 * @param callable $patch      fn(array &$config): bool
 * @return array{ok:bool, reason:string, config:array} `reason` is one of
 *         'lock_open_failed' or 'lock_failed' (qs_config_lock()), 'read_failed',
 *         'write_failed', 'abandoned', 'refused' (the size check: answer
 *         qs_small_write_refused()), or ''.
 */
function qs_config_mutate(string $configPath, callable $patch): array
{
    $lockHandle = qs_config_lock($configPath, $lockFailure);
    if ($lockHandle === null) {
        return ['ok' => false, 'reason' => $lockFailure, 'config' => []];
    }

    try {
        return qs_config_mutate_locked($configPath, $patch);
    } finally {
        qs_config_unlock($lockHandle);
    }
}

/** Patch a freshly read config while the caller holds its lock, including any follow-up writes or rollback. */
function qs_config_mutate_locked(string $configPath, callable $patch): array
{
    $fail = static fn(string $why): array => ['ok' => false, 'reason' => $why, 'config' => []];

    // Read FRESH. `include` rather than `require` so a missing file is a
    // reported failure, not a fatal; opcache is invalidated first because the
    // last writer may have been this same request.
    clearstatcache(true, $configPath);
    qs_opcache_invalidate($configPath);
    $config = @include $configPath;
    if (!is_array($config)) {
        return $fail('read_failed');
    }

    if ($patch($config) !== true) {
        return ['ok' => false, 'reason' => 'abandoned', 'config' => $config];
    }

    // The size check (qs_small_write_guard): a refusal leaves the file as it is,
    // and the caller answers qs_small_write_refused().
    $content = "<?php\n\nreturn " . var_export($config, true) . ";\n";
    require_once __DIR__ . '/quota.php';
    if (!qs_small_write_guard($configPath, strlen($content))) {
        return $fail('refused');
    }

    $written = qs_config_write($configPath, $content);

    if (!$written) {
        return $fail('write_failed');
    }

    return ['ok' => true, 'reason' => '', 'config' => $config];
}

/** Whether a config points at this image as its favicon. */
function qs_favicon_names_image(array $config, string $filename): bool
{
    return ($config['FAVICON_PATH'] ?? null) === '/assets/images/' . $filename;
}

/**
 * Keep `CONFIG['FAVICON_PATH']` honest when the asset it points at moves or goes.
 *
 * `editFavicon` stores a POINTER rather than copying the image, which is what
 * stops backup files piling up in `assets/images/` — but a pointer can dangle,
 * and the old copy-based command could not. Deleting or renaming the chosen
 * image has to travel to the pointer, or the site emits an icon link to a file
 * that is not there.
 *
 * Deliberately silent about the common case: if the pointer names some OTHER
 * asset (or is unset), nothing is written. Callers delete assets in batches, and
 * a config rewrite per file would be wasteful and noisy.
 *
 * @param string      $projectPath Project root (the one holding config.php)
 * @param string      $oldName     Asset filename as it was
 * @param string|null $newName     Its new filename, or null when it was deleted
 * @param resource|null $configLock The caller's config lock, if it spans other writes
 * @return string 'unchanged' when the pointer does not name the asset (nothing to
 *                do), 'repointed' when it was moved to the new name or cleared,
 *                'failed' when it names the asset and config.php could not be
 *                locked, read or written: it still names the old file
 */
function qs_favicon_repoint(string $projectPath, string $oldName, ?string $newName, $configLock = null): string
{
    $configPath = $projectPath . '/config.php';
    if (!is_file($configPath)) {
        return 'unchanged';
    }

    // Cheap pre-check against the request's own snapshot, so the overwhelmingly
    // common "this asset is not the favicon" case (another asset's pointer, or
    // none) costs no lock and no re-read, and a project without a favicon is never
    // told its favicon could not be updated. qs_config_mutate re-reads FRESH under
    // the lock and re-tests before writing, so a stale CONSTANT here can only skip
    // work, never corrupt.
    if (defined('CONFIG') && !qs_favicon_names_image(CONFIG, $oldName)) {
        return 'unchanged';
    }

    // FAVICON_PATH's one rule (projectSettings.php): a renamed favicon keeps its
    // pointer only if the new path follows it; otherwise the pointer is cleared,
    // never written invalid and never left naming a file that is gone.
    require_once SECURE_FOLDER_PATH . '/src/functions/projectSettings.php';
    $newPath = $newName === null ? null : '/assets/images/' . $newName;
    if ($newPath !== null && qs_project_setting_error('FAVICON_PATH', $newPath) !== null) {
        $newPath = null;
    }

    $patch = static function (array &$config) use ($oldName, $newPath): bool {
        if (!qs_favicon_names_image($config, $oldName)) {
            return false;   // not ours — abandon, leave the file untouched
        }
        if ($newPath === null) {
            unset($config['FAVICON_PATH']);
        } else {
            $config['FAVICON_PATH'] = $newPath;
        }
        return true;
    };
    $result = $configLock === null ? qs_config_mutate($configPath, $patch) : qs_config_mutate_locked($configPath, $patch);

    if ($result['ok']) {
        return 'repointed';
    }
    // A fresh read that finds another pointer abandons the write: nothing to do.
    // A lock, a read or a write that failed (a size check's refusal included,
    // which the caller answers as itself) leaves the old pointer in place.
    return $result['reason'] === 'abandoned' ? 'unchanged' : 'failed';
}

/**
 * The answer of an asset writer (uploadAsset, editAsset, deleteAsset) when the
 * asset list (AssetMetadataManager::save()) or the favicon setting
 * (qs_favicon_repoint()) could not be written, for any reason but a size check's
 * refusal, which is answered as itself. The message says what was kept: an upload
 * is not kept and an edit is taken back whole, while a delete cannot be, so its
 * answer names what was not saved. The Media page follows a delete on exactly
 * this status and code (assets.js deletedButListNotSaved()).
 */
function qs_asset_write_failed(string $message, array $data): ApiResponse
{
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    return ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage($message)
        ->withData($data);
}

/** Where QuickSite's own documents are read, on the released branch: a file's name and its section follow. */
const QS_DOCS_URL = 'https://github.com/Sangiovanni/quicksite/blob/main/docs/';

/**
 * The QuickSite version this installation is running, read from the VERSION
 * file at the installation root.
 *
 * Shared because more than one reader reports it: build.php stamps it into
 * build_manifest.json (which getBuild merges, so every builds-page row shows
 * it), and the panel shows it in its footer and on Settings.
 * A hardcoded literal here reported a version that was never released.
 *
 * @return string|null Trimmed VERSION contents, or null when it cannot be read
 */
function qs_local_version(): ?string {
    $candidates = [
        defined('SERVER_ROOT') ? SERVER_ROOT . '/VERSION' : null,
        SECURE_FOLDER_PATH . '/../VERSION',      // secure/ is a sibling of public/
        SECURE_FOLDER_PATH . '/../../VERSION',   // fallback for a nested layout
    ];

    foreach ($candidates as $path) {
        if ($path === null) { continue; }
        $real = realpath($path);
        if ($real !== false && is_file($real)) {
            $content = trim((string)@file_get_contents($real));
            if ($content !== '') { return $content; }
        }
    }

    return null;
}
