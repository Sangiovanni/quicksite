<?php

// Prevent direct access
if (!defined('SECURE_FOLDER_PATH')) {
    die('Direct access not allowed');
}

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/classes/UrlPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/classes/TagRegistry.php';

/**
 * Writer-side node-param safety — the reject-on-store companion to the render
 * gate. The renderer already blocks raw `on*` handlers and neutralises dangerous
 * URL schemes AT RENDER; the write side rejects them too, so stored JSON never
 * holds the payload and the author gets an immediate error instead of a
 * silently-dropped attribute.
 *
 * Two layers, one policy:
 *   - firstUnsafeParam()                one node's params;
 *   - qs_first_unsafe_structure_param() a WHOLE structure — every node a render
 *     can reach, plus the rule only a node's full attribute list can answer:
 *     no attribute named twice in any mix of letter case.
 * And what a binding may name (qs_binding_attribute_refusal()): the first layer
 * applies it to `data-bind-attr`, and ApiEndpointManager to a response binding's
 * `attribute`, as qs.js applies it in the browser.
 *
 * ⚠ EVERY COMMAND THAT WRITES A STRUCTURE calls the second on exactly what it
 * is about to write, and refuses with qs_unsafe_structure_param_response().
 * There is no shared structure writer to hang the check on, so a new writer
 * that skips the call is a writer the gate does not reach. The only writes
 * without the call are the engine's constant seeds — a new project's first
 * pages, menu and footer, a new route's empty page, a policy page's empty
 * parent pages, the consent banner with no policy link — because nothing from
 * a request or a stored file reaches them.
 */

if (!function_exists('qs_binding_attribute_refusal')) {
    /**
     * WHAT A BINDING MAY WRITE, on the write side. A binding names an attribute
     * that qs.js sets in the browser, after the page is rendered, with a value
     * from data: a list item's `data-bind-attr`, an endpoint's scalar response
     * binding. It may name only what an author could write in the page's
     * structure, judged as the render gate judges that structure:
     *   - a name outside `html_attribute_name` is refused;
     *   - an event-handler name, in any letter case: the render gate compiles a
     *     handler only from {{call:...}} written in the page, and a value from
     *     data is never compiled;
     *   - `srcdoc` on any element, and `src` or `sandbox` on an iframe: the
     *     render paths decide a frame's sandbox from the src and srcdoc they
     *     render (IframeSandbox), and nothing decides it again in the browser;
     *   - any name starting `data-consent-`, in any letter case: qs.js reads
     *     those on the consent banner and popup to decide what a click records
     *     (`data-consent-action`, `data-consent-toggle`), and data from an API is
     *     not the author;
     *   - `content` and `http-equiv` on a meta: together they make a refresh,
     *     whose address the render paths check only as the page holds it when
     *     it is served (UrlPolicy::safeRefreshContent()).
     * A URL attribute stays nameable: its VALUE comes from data, so only the
     * runtime can hold it to UrlPolicy's allowlist.
     *
     * THE RUNTIME IS THE GATE (qs.js _qsBoundAttributeRefusal(), the same
     * verdict): a structure stored before this rule, a name a placeholder fills
     * at render and an element only a selector finds all reach the browser
     * unjudged here. What this adds is an immediate error for the author. Change
     * the two together.
     *
     * @param string      $name the attribute a binding would write
     * @param string|null $tag  the element's tag, when the caller knows it; null
     *                          judges what the name alone can tell
     * @return string|null why it is refused, in words an author reads; null when it may be written
     */
    function qs_binding_attribute_refusal(string $name, ?string $tag = null): ?string {
        if (!TagRegistry::isRenderableAttributeName($name)) {
            return "'{$name}' is not a valid HTML attribute name (letters, digits, underscore, colon and hyphen only).";
        }
        // The name passed the charset above, so it is ASCII and strtolower folds it as a browser does.
        $folded = strtolower($name);
        if (preg_match('/^on[a-z]+$/D', $folded)) {
            return "'{$name}' is an event handler, which takes only {{call:...}} written in the page, never a value from data.";
        }
        if ($folded === 'srcdoc') {
            return "'{$name}' would put a whole page from data into a frame.";
        }
        if (($folded === 'src' || $folded === 'sandbox') && $tag !== null && strtolower($tag) === 'iframe') {
            return "an iframe's '{$name}' is fixed when the page is served, as its sandbox follows the address the page holds then.";
        }
        if (strpos($folded, 'data-consent-') === 0) {
            return "'{$name}' belongs to the consent banner and popup, where it decides what a click records: only the page sets it, never data.";
        }
        if (($folded === 'content' || $folded === 'http-equiv') && $tag !== null && strtolower($tag) === 'meta') {
            return "a meta's '{$name}' is fixed when the page is served, as data could turn it into a refresh to another address.";
        }
        return null;
    }
}

/**
 * Returns a human-readable error for the first unsafe param, or null if clean.
 * $tag, when the caller knows the node's, lets a binding's target be judged
 * against it (an iframe's src); without it the name alone is judged.
 */
if (!function_exists('firstUnsafeParam')) {
    function firstUnsafeParam(array $params, ?string $tag = null): ?string {
        foreach ($params as $name => $value) {
            // ── THE NAME, BEFORE THE VALUE GUARD ──────────────────────────
            //
            // DEFENCE IN DEPTH, not the fix. The load-bearing gate is in the
            // two renderers (TagRegistry::isRenderableAttributeName): existing
            // projects already hold un-gated structures, and no write-side
            // check can retroactively clean data that is already stored. What
            // this adds is an immediate error for the author instead of an
            // attribute that silently disappears from the page.
            //
            // ⚠ It runs BEFORE the value guard on purpose. That guard skips a
            // non-string or empty value, and the compiler's boolean branch
            // emits the bare name — so a hostile name paired with `true` would
            // have walked straight past a check placed after it.
            //
            // Cast because PHP turns a numeric JSON object key into an int.
            $name = (string) $name;
            if (!TagRegistry::isRenderableAttributeName($name)) {
                return "Attribute name '{$name}' is not a valid HTML attribute name "
                     . '(letters, digits, underscore, colon and hyphen only).';
            }

            // ── A BINDING'S TARGET, BEFORE THE VALUE GUARD TOO ────────────
            //
            // `data-bind-attr` names the attribute qs.js writes with a value
            // from data, so its VALUE is a name, judged by the binding rule
            // above. A number renders as its digits and is judged as that
            // text; `true` renders the bare name, which names nothing. Both
            // render paths draw this value as written (no marker is removed
            // outside a translatable attribute), so the name judged is the one
            // the page will hold. A value holding a placeholder is filled when
            // the page is served, so only the runtime can judge it: it passes
            // here, and qs.js refuses it there.
            if (strtolower($name) === 'data-bind-attr' && (is_string($value) || is_int($value) || is_float($value))) {
                $target = (string) $value;
                if ($target !== '' && strpos($target, '{{') === false) {
                    $refusal = qs_binding_attribute_refusal($target, $tag);
                    if ($refusal !== null) {
                        return "Attribute '{$name}' names '{$target}', which a binding cannot write: {$refusal}";
                    }
                }
            }

            if (!is_string($value) || $value === '') {
                continue;
            }
            // Raw event handler — must use {{call:...}} (mirrors renderAttribute).
            if (preg_match('/^on[a-z]+$/i', $name) && strpos($value, '{{call:') === false) {
                return "Attribute '{$name}' must use {{call:...}} syntax, not raw JavaScript.";
            }
            // Dangerous URL scheme on a URL-sink attribute (mirrors UrlPolicy).
            // sanitize() returns '#' for a disallowed scheme / control chars;
            // guard the legitimate literal '#' anchor so it isn't rejected.
            // An attribute that lists several addresses (a `srcset`, an
            // `imagesrcset`, a `ping`) has each one judged as the render paths
            // judge it (UrlPolicy::refusedAddress()); the whitespace between
            // them is no control character there.
            if (UrlPolicy::isUrlAttribute($name) && UrlPolicy::refusedAddress($name, $value) !== null) {
                $uses = UrlPolicy::isSrcsetAttribute($name) ? 'lists a file whose address uses'
                    : (UrlPolicy::isAddressListAttribute($name) ? 'lists an address that uses' : 'uses');
                return "Attribute '{$name}' {$uses} a disallowed URL scheme (only http, https, mailto, tel are allowed).";
            }
        }
        return null;
    }
}

if (!function_exists('qs_first_unsafe_structure_param')) {
    /**
     * Walk a WHOLE structure and return the first attribute a writer must
     * refuse, or null when every node passes.
     *
     * WHAT IT REACHES is derived from the two render paths and NodeNavigator,
     * because a walker that misses a nesting leaves a door open:
     *   - both stored shapes — a list of nodes (page, menu, footer, consent
     *     layer) and a single root node (a component file), told apart the way
     *     the renderer tells them apart;
     *   - `children`, recursively;
     *   - a component instance's own `params`: the renderer merges them into the
     *     component's root element, so they are rendered attributes;
     *   - `slots`: no render path emits them today, but NodeNavigator addresses
     *     the nodes inside them (`0.slots.header.1`), and an addressable node is
     *     a writable one.
     * A component instance's `data` is NOT a nesting. It binds scalar values
     * into the component's own strings and a non-scalar is never rendered, so it
     * holds no node. A bad VALUE reaching an attribute that way is the render
     * gate's catch: the write side would have to compose the page with the
     * component's file to see it.
     *
     * BEFORE ANYTHING ELSE, THE NODE'S SHAPE (qs_node_shape_error()): a node is
     * a list of named parts, and each part is of the kind the render paths read.
     *
     * THEN, IN ATTRIBUTE ORDER, THE FIRST OF:
     *   1. whatever firstUnsafeParam() refuses — reused one attribute at a time,
     *      which is also what lets the failure name its attribute;
     *   2. a name already used on the node in another letter case. Attribute
     *      names are case-insensitive, so `src` and `SRC` are ONE attribute to a
     *      browser, which keeps the first and ignores the rest — and the sandbox
     *      of an iframe carrying both would describe only one of them. The
     *      collision is DETECTED on folded names and nothing is stored folded:
     *      SVG's `viewBox` means something only in that case, and every API
     *      client reads the structure back as it was written.
     * Then, on a meta whose attributes all passed, a refresh to a refused address
     * (qs_unsafe_refresh_param()): its `http-equiv` and its `content` together.
     *
     * Params are checked on every node whatever its kind, a text node's
     * included: no render path emits those, but no legitimate writer puts
     * params there either, and a gate refuses what it cannot vouch for.
     *
     * @param mixed $structure decoded structure (list of nodes, or one node)
     * @return array{node:string, attribute:string, message:string}|null
     *         `node` is the address NodeNavigator uses — "0.2.1", or "root" for a
     *         component file's root element, whose children are "0", "1", …
     */
    function qs_first_unsafe_structure_param($structure, bool $page = false, bool $drawing = false,
        ?callable $componentReader = null): ?array {
        require_once __DIR__ . '/repeatPolicy.php';
        if (!is_array($structure)) {
            return null;
        }
        if (qs_structure_is_node($structure)) {
            return qs_first_unsafe_node_param($structure, 'root', $page, [], false, $drawing, $componentReader);
        }
        foreach ($structure as $index => $node) {
            $failure = qs_first_unsafe_node_param($node, (string) $index, $page, [], false, $drawing, $componentReader);
            if ($failure !== null) {
                return $failure;
            }
        }
        return null;
    }
}

/** Is a structure one node rather than nodes side by side, whichever of a node's keys it holds? A root with only params or children is one too. */
function qs_structure_is_node(array $structure): bool
{
    return isset($structure['tag']) || isset($structure['component']) || isset($structure['textKey'])
        || isset($structure['params']) || isset($structure['children']) || array_key_exists('repeat', $structure)
        || array_key_exists('__enums__', $structure);
}

/** Check a structure write together with the repeat pages that may use it. */
function qs_structure_write_error($structure, string $type, ?string $name): ?array
{
    $error = qs_first_unsafe_structure_param($structure, $type === 'page');
    if ($error !== null || $type !== 'component' || $name === null) {
        return $error;
    }
    return qs_repeat_component_change_error(PROJECT_PATH, [$name => $structure]);
}

/**
 * Check a structure a node has just been taken out of: refused for a fault the removal makes, never for one that was
 * there. Refused for an old one, a page with two wrong nodes could be rid of neither; let through because of it, a
 * removal could stop a page.
 *
 * ⚠ The gate answers the first fault alone, and an old one can stand before a new one. So when the result is refused,
 * EVERY fault of both sides is read (qs_structure_faults()) and the two lists are compared. A fault is known by what is
 * wrong and by the node it is on, never by the node's address, which a removal moves. A component's own structure is
 * compared first, then each page with a repeat, read with the component as it was and as it would be, the old faults of
 * every component set aside: what is left on a page is what the removal does to it.
 *
 * @return array|null the first new fault, as the gate answers it, with the page's route in `file` when it is another file's
 */
function qs_structure_removal_error($before, $after, string $type, ?string $name): ?array
{
    if (qs_structure_write_error($after, $type, $name) === null) {
        return null;
    }
    $isComponent = $type === 'component' && $name !== null;
    $stored = qs_repeat_component_reader(PROJECT_PATH);
    // A component as a page reads it on one side, without the faults of its own.
    $reader = static fn($own): Closure => static function (string $component) use ($own, $isComponent, $name, $stored): ?array {
        $structure = $isComponent && $component === $name ? $own : $stored($component);
        return is_array($structure) ? qs_structure_faults($structure, false, null)[1] : null;
    };
    $new = static function (array $was, array $is): ?array {
        foreach ($was as [, $key]) {
            $known[$key] = ($known[$key] ?? 0) + 1;
        }
        foreach ($is as [$fault, $key]) {
            if (($known[$key] ?? 0) === 0) {
                return $fault;
            }
            $known[$key]--;
        }
        return null;
    };
    $page = $type === 'page';
    $fault = $new(qs_structure_faults($before, $page, $reader($before))[0], qs_structure_faults($after, $page, $reader($after))[0]);
    if ($fault !== null || !$isComponent) {
        return $fault;
    }
    require_once __DIR__ . '/runtimePlaceholders.php';
    foreach (scanAllPageJsonFiles(PROJECT_PATH) as $file) {
        $structure = json_decode((string) @file_get_contents($file['path']), true);
        if (is_array($structure) && qs_structure_has_repeat($structure)) {
            $fault = $new(qs_structure_faults($structure, true, $reader($before))[0], qs_structure_faults($structure, true, $reader($after))[0]);
            if ($fault !== null) {
                return $fault + ['file' => $file['route']];
            }
        }
    }
    return null;
}

/**
 * Every fault the gate finds in a structure, and the structure without them: the gate asked again and again, what it
 * names set right each time (a part of another kind given an empty one of its own, a refused attribute taken off, else
 * an empty text in the node's place).
 *
 * @return array{0: list<array{0: array, 1: string}>, 1: mixed} [the faults, each as the gate answers it with the key it
 *         is known by, whatever its address], and the structure without them
 */
function qs_structure_faults($structure, bool $page, ?callable $componentReader): array
{
    $structure = qs_structure_numbered($structure);
    $faults = [];
    $seen = [];
    while (($fault = qs_first_unsafe_structure_param($structure, $page, false, $componentReader)) !== null) {
        if (count($faults) > 0 && end($faults)[0] === $fault) {
            break; // set right without effect: the reading ends here, on both sides of a comparison alike
        }
        $node = &qs_structure_node_at($structure, (string) $fault['node']);
        $attribute = (string) ($fault['attribute'] ?? '');
        $faults[] = [$fault, json_encode([$attribute, $fault['reason'] ?? '', $fault['message'], $node], JSON_PARTIAL_OUTPUT_ON_ERROR)];
        $place = $fault['node'] . ' ' . $attribute;
        if (is_array($node) && !isset($seen[$place]) && ($fault['reason'] ?? '') === 'invalid_type' && array_key_exists($attribute, $node)
            && $attribute !== 'component') {
            // Still a node of its kind, drawn where it stands, with its children read as they are.
            $node[$attribute] = ['tag' => 'div', 'textKey' => '__RAW__'][$attribute] ?? [];
        } elseif (is_array($node) && !isset($seen[$place]) && is_array($node['params'] ?? null) && array_key_exists($attribute, $node['params'])) {
            unset($node['params'][$attribute]);
        } else {
            // An empty text: a node the gate takes anywhere, the others keeping their addresses.
            $node = ['textKey' => '__RAW__'];
        }
        $seen[$place] = true;
        unset($node);
    }
    return [$faults, $structure];
}

/**
 * A structure whose nodes are all numbered: nodes stored under names (an object where a list is meant, whose names may
 * hold the dot an address is cut at) stand in a list, in the same order. A fault is known by its node, not by its address.
 */
function qs_structure_numbered($structure)
{
    if (!is_array($structure)) {
        return $structure;
    }
    if (!qs_structure_is_node($structure) && !isset($structure['slots'])) {
        return array_map('qs_structure_numbered', array_values($structure));
    }
    foreach (['children', 'slots'] as $part) {
        if (is_array($structure[$part] ?? null)) {
            $structure[$part] = array_map('qs_structure_numbered', array_values($structure[$part]));
        }
    }
    return $structure;
}

/** The node at the address the gate names one by ('0.2.1', 'root', '0.slots.head.1'), by reference. */
function &qs_structure_node_at(&$structure, string $address)
{
    $at = &$structure;
    $parts = explode('.', $address);
    // A list's first number is one of its nodes; in a single root node every number is a child's.
    $inNode = !is_array($structure) || !array_is_list($structure);
    if ($parts[0] === 'root') {
        array_shift($parts);
        $inNode = true;
    }
    while ($parts !== []) {
        $part = array_shift($parts);
        if ($part === 'slots' && $parts !== []) {
            $at = &$at['slots'][array_shift($parts)];
            if ($parts !== [] && $parts[0] !== 'slots' && is_array($at) && array_is_list($at)) {
                $at = &$at[(int) array_shift($parts)];
            }
        } elseif ($inNode) {
            $at = &$at['children'][ctype_digit($part) ? (int) $part : $part];
        } else {
            $at = &$at[ctype_digit($part) ? (int) $part : $part];
        }
        $inNode = true;
    }
    return $at;
}

if (!function_exists('qs_node_shape_error')) {
    /**
     * Everything that makes a node no node the render paths can read, [] when
     * nothing does. THE ONE READING OF A NODE'S SHAPE: the gate refuses the first
     * (qs_node_shape_error()), and what a stored node is drawn from is made of
     * them all (qs_node_to_draw()).
     *
     * They read `tag`, `textKey` and `component` as texts, and `params`,
     * `children`, `data` and `__enums__` as lists or objects. A part of another
     * kind stops the page it is on, and every build of the project. A part that
     * is null is a part left out. A number is a text key's text: it is shown as
     * its digits.
     *
     * An attribute's value is one text, number or yes-or-no: a list or an object
     * is drawn by no surface (each drops the attribute), and joined to the
     * component's own class or style where a page places one.
     *
     * @param mixed $node
     * @return list<array{0:string, 1:string, 2:string}> each: what it is ('node', 'text', 'list' or 'attribute'), the part
     *         at fault ('' for the node itself), and why
     */
    function qs_node_shape_errors($node): array {
        if (!is_array($node)) {
            return [['node', '', 'A node is an object with a tag, a textKey or a component, not ' . qs_shape_name($node) . '.']];
        }
        $errors = [];
        foreach (['tag', 'textKey', 'component'] as $part) {
            if (isset($node[$part]) && !is_string($node[$part])
                && !($part === 'textKey' && (is_int($node[$part]) || is_float($node[$part])))) {
                $errors[] = ['text', $part, "A node's {$part} is a text, not " . qs_shape_name($node[$part]) . '.'];
            }
        }
        foreach (['params' => 'an object of attributes', 'children' => 'a list of nodes', 'data' => 'an object of values',
            '__enums__' => 'an object of choices'] as $part => $expected) {
            if (isset($node[$part]) && !is_array($node[$part])) {
                $errors[] = ['list', $part, "A node's {$part} is {$expected}, not " . qs_shape_name($node[$part]) . '.'];
            }
        }
        foreach (is_array($node['params'] ?? null) ? $node['params'] : [] as $name => $value) {
            if (is_array($value)) {
                $errors[] = ['attribute', (string) $name, "An attribute's value is one text or number, not " . qs_shape_name($value) . '.'];
            }
        }
        return $errors;
    }

    /**
     * The first of them, or null: what the gate refuses a node for, and what the console's list of nodes names one by.
     *
     * @param mixed $node
     * @return array{0:string, 1:string}|null the part at fault ('' for the node itself), and why
     */
    function qs_node_shape_error($node): ?array {
        $first = qs_node_shape_errors($node)[0] ?? null;
        return $first === null ? null : [$first[1], $first[2]];
    }

    /**
     * A stored node as the render paths read it, or null for one they leave out.
     *
     * A structure written before the rule above can still hold what it refuses. The
     * page, the editor and a build draw the rest of it, so that its author can open
     * the page and take the node out: a node that is none, or whose tag, textKey or
     * component is no text, is left out; a part that is no list and no object where
     * one is read is read as empty; an attribute whose value is a list or an object
     * is dropped. The error log has one line for the node: the page as its route
     * names it, the node's address and the parts at fault, never what they hold.
     *
     * ⚠ Asked by JsonToHtmlRenderer and JsonToPhpCompiler alike: the two leave out the
     * same nodes. The gate asks it too when it reads a page about to be drawn, and
     * says nothing: the one that draws the page does.
     *
     * @param mixed       $node
     * @param string|null $page    what is drawn, for the log; null writes no line
     * @param array       $address the node's, number by number
     */
    function qs_node_to_draw($node, ?string $page = null, array $address = []): ?array {
        $errors = qs_node_shape_errors($node);
        if ($errors === []) {
            return $node;
        }
        $parts = [];
        $leftOut = false;
        foreach ($errors as [$what, $part]) {
            $parts[] = $part === '' ? 'no node' : ($what === 'attribute' ? "attribute {$part}" : $part);
            if ($what === 'node' || $what === 'text') {
                $leftOut = true;
            } elseif ($what === 'list') {
                $node[$part] = [];
            } else {
                unset($node['params'][$part]);
            }
        }
        if ($page !== null) {
            error_log("[structure] {$page} node " . implode('.', $address) . ' ' . ($leftOut ? 'left out' : 'drawn without a part')
                . ', of a wrong shape: ' . implode(', ', $parts));
        }
        return $leftOut ? null : $node;
    }

    /** The kind of a decoded JSON value, as a sentence names it. */
    function qs_shape_name($value): string {
        return match (true) {
            is_array($value) => array_is_list($value) ? 'a list' : 'an object',
            is_string($value) => 'a text',
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            default => 'a number',
        };
    }
}

if (!function_exists('qs_first_unsafe_node_param')) {
    /**
     * Single-node recursion behind qs_first_unsafe_structure_param().
     *
     * @param mixed  $node
     * @param string $path this node's address
     * @return array|null
     */
    function qs_first_unsafe_node_param($node, string $path, bool $page, array $aliases = [], bool $generated = false,
        bool $drawing = false, ?callable $componentReader = null, array $componentStack = [], array $rowEnums = []): ?array {
        // A stored page is drawn without the node, or the part, that is of a wrong shape (qs_node_to_draw()).
        $shape = $drawing ? null : qs_node_shape_error($node);
        if ($drawing) {
            $node = qs_node_to_draw($node);
            if ($node === null) {
                return null;
            }
        }
        if ($shape !== null) {
            return ['node' => $path, 'attribute' => $shape[0], 'reason' => 'invalid_type', 'message' => $shape[1]];
        }

        $generated = $generated || isset($node['generatedBy']);
        $repeatError = qs_repeat_node_error($node, $page, $aliases, $generated, $drawing);
        if ($repeatError !== null) {
            return ['node' => $path, 'attribute' => $repeatError[0], 'message' => $repeatError[1], 'reason' => $repeatError[2]];
        }

        $placement = $aliases !== [] && isset($node['component']);
        if ($placement || ($componentStack !== [] && (isset($node['textKey'])
            || (is_string($node['tag'] ?? null) && TagRegistry::isVoidElement($node['tag']))))) {
            $hidden = qs_repeat_token_error($node['children'] ?? null, $aliases, false)
                ?? qs_repeat_enum_sink_error($node['children'] ?? null, $rowEnums);
            if ($hidden !== null) {
                return ['node' => $path, 'attribute' => 'children', 'reason' => 'repeat_hidden', 'message' => $hidden];
            }
        }
        if ($rowEnums !== []) {
            $other = $node;
            unset($other['children']);
            if ($placement) {
                unset($other['data'], $other['params']);
            } elseif (isset($node['textKey']) && is_string($node['textKey'])) {
                $text = $node['textKey'];
                $slot = str_starts_with($text, '__RAW__') ? substr($text, 7) : $text;
                if (isset($rowEnums[$slot])) {
                    unset($other['textKey']);
                }
            } elseif (is_array($other['params'] ?? null)) {
                foreach ($other['params'] as $attribute => $value) {
                    if (strtolower((string) $attribute) === 'class' && is_string($value)) {
                        // Split where a browser splits a class list (ASCII whitespace, not a vertical tab), so no
                        // enum option is ever joined to a fixed part of a class name once drawn.
                        foreach (preg_split('/[ \t\n\f\r]+/', $value) as $class) {
                            if (!isset($rowEnums[$class]) && qs_repeat_enum_sink_error($class, $rowEnums) !== null) {
                                return ['node' => $path, 'attribute' => 'class',
                                    'reason' => 'repeat_class', 'message' => 'An enum slot must supply complete class names.'];
                            }
                        }
                        unset($other['params'][$attribute]);
                    }
                }
            }
            $error = qs_repeat_enum_sink_error($other, $rowEnums);
            if ($error !== null) {
                return ['node' => $path, 'attribute' => 'enum', 'reason' => 'repeat_enum', 'message' => $error];
            }
        }
        if ($placement) {
            $failure = qs_repeat_component_error($node, $path, $aliases, $componentReader, $componentStack, $rowEnums);
            if ($failure !== null) {
                return $failure;
            }
        }
        if ($componentStack !== [] && !$placement && !isset($node['textKey'])
            && (!is_string($node['tag'] ?? null) || !TagRegistry::isAllowed($node['tag']))) {
            return ['node' => $path, 'attribute' => 'tag', 'reason' => 'repeat_tag', 'message' => 'The component node has no drawable tag.'];
        }

        if (!$placement && isset($node['params']) && is_array($node['params'])) {
            $seen = [];
            // The tag the node renders with, so a binding is judged against it (an
            // iframe's src). A component instance's params land on the root of
            // the component's file, a tag this walk does not read: the runtime
            // judges those.
            $tag = isset($node['tag']) && is_string($node['tag']) ? $node['tag'] : null;
            foreach ($node['params'] as $name => $value) {
                $name = (string) $name;
                $unsafe = firstUnsafeParam([$name => $value], $tag);
                if ($unsafe !== null) {
                    return ['node' => $path, 'attribute' => $name, 'message' => $unsafe];
                }
                // The name passed the gate above, so it is ASCII and strtolower
                // folds it exactly as the render paths fold `src` and `sandbox`.
                $folded = strtolower($name);
                if (isset($seen[$folded])) {
                    return [
                        'node' => $path,
                        'attribute' => $name,
                        'message' => "Attribute '{$name}' repeats '{$seen[$folded]}'. Attribute names are "
                                   . 'case-insensitive, so a browser keeps the first of the two and '
                                   . 'ignores the other. Remove one of them.',
                    ];
                }
                $seen[$folded] = $name;
            }
            if ($tag !== null && strtolower($tag) === 'meta') {
                $refresh = qs_unsafe_refresh_param($node['params']);
                if ($refresh !== null) {
                    return ['node' => $path] + $refresh;
                }
            }
        }

        $childBase = $path === 'root' ? '' : $path . '.';
        if (isset($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as $index => $child) {
                $failure = qs_first_unsafe_node_param($child, $childBase . $index, $page, $aliases, $generated, $drawing,
                    $componentReader, $componentStack, $rowEnums);
                if ($failure !== null) {
                    return $failure;
                }
            }
        }

        if (isset($node['slots']) && is_array($node['slots'])) {
            foreach ($node['slots'] as $slotName => $content) {
                if (!is_array($content)) {
                    continue;
                }
                $slotPath = $path . '.slots.' . $slotName;
                // NodeNavigator's reading: a list is a run of nodes, anything
                // else is one node.
                if ($content === [] || array_keys($content) === range(0, count($content) - 1)) {
                    foreach ($content as $index => $slotNode) {
                        $failure = qs_first_unsafe_node_param($slotNode, $slotPath . '.' . $index, false);
                        if ($failure !== null) {
                            return $failure;
                        }
                    }
                } else {
                    $failure = qs_first_unsafe_node_param($content, $slotPath, false);
                    if ($failure !== null) {
                        return $failure;
                    }
                }
            }
        }

        return null;
    }
}

if (!function_exists('qs_unsafe_refresh_param')) {
    /**
     * A meta's refresh to a refused address, which only the whole node can show:
     * its `http-equiv` makes its `content` a refresh, and the address sits inside
     * that text (UrlPolicy::refreshAddress()). Judged on the first attribute of
     * each name in any letter case, as a browser keeps the first, and on each
     * value as a page draws it: as written, since neither attribute is
     * translatable and no marker is removed from either. A value a placeholder
     * fills when the page is served is judged as written here, as an href is,
     * and drawn safe by both render paths once it is filled.
     *
     * @param array $params one meta node's params
     * @return array{attribute:string, message:string}|null
     */
    function qs_unsafe_refresh_param(array $params): ?array {
        $first = [];
        foreach ($params as $name => $value) {
            $folded = strtolower((string) $name);
            if (($folded === 'http-equiv' || $folded === 'content') && !isset($first[$folded])) {
                $first[$folded] = [(string) $name, $value];
            }
        }
        if (!isset($first['http-equiv'], $first['content'])) {
            return null;
        }
        $httpEquiv = $first['http-equiv'][1];
        $content = $first['content'][1];
        if (!is_string($httpEquiv) || !is_string($content) || !UrlPolicy::isRefresh($httpEquiv)) {
            return null;
        }
        $at = UrlPolicy::refreshAddress($content);
        if ($at === null || !UrlPolicy::isRefused(substr($content, $at[0], $at[1]))) {
            return null;
        }
        return [
            'attribute' => $first['content'][0],
            'message'   => "Attribute '{$first['content'][0]}' makes this meta refresh the page to an address with a "
                         . 'disallowed URL scheme (only http, https, mailto, tel are allowed).',
        ];
    }
}

if (!function_exists('qs_first_unsafe_param_in_tree')) {
    /**
     * Verify every structure a project-shaped directory holds, for the commands
     * that copy a whole tree in (restoreBackup, cloneProject). They must check
     * EVERYTHING they would bring in before they write ANYTHING: a half-restored
     * project is worse than a refused one.
     *
     * Reads `templates/model/json/**` (each file is a structure) and `snippets/**`
     * (each file wraps one under `structure`) — the two places a project keeps
     * structures, and the same two an import's gates read. Files are visited in
     * sorted order, so the same tree always reports the same first failure. A
     * file that does not decode is skipped: no render path can read it either.
     *
     * @param string $root a project directory, or a backup of one
     * @return array|null the first failure, with `file` relative to $root
     */
    function qs_first_unsafe_param_in_tree(string $root): ?array {
        require_once __DIR__ . '/repeatPolicy.php';
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $readComponent = qs_repeat_component_reader($root);
        foreach (['templates/model/json' => false, 'snippets' => true] as $subdir => $wrapped) {
            $dir = $root . '/' . $subdir;
            if (!is_dir($dir)) {
                continue;
            }
            $files = [];
            $walk = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD // a page deleted meanwhile takes its folder away
            );
            foreach ($walk as $file) {
                if ($file->isFile() && strtolower($file->getExtension()) === 'json') {
                    $files[] = str_replace('\\', '/', $file->getPathname());
                }
            }
            sort($files);
            foreach ($files as $path) {
                $data = json_decode((string) @file_get_contents($path), true);
                if (!is_array($data)) {
                    continue;
                }
                $relativePath = substr($path, strlen($root) + 1);
                $failure = qs_first_unsafe_structure_param(
                    $wrapped ? ($data['structure'] ?? null) : $data,
                    qs_repeat_is_page_file($relativePath),
                    false,
                    $readComponent
                );
                if ($failure !== null) {
                    $failure['file'] = $relativePath;
                    return $failure;
                }
            }
        }
        return null;
    }
}

if (!function_exists('qs_unsafe_structure_param_response')) {
    /**
     * The refusal every structure writer returns, so every writer fails the same
     * way: the code and reason addNode and editNode already answer a
     * firstUnsafeParam failure with, plus WHERE — the node, the attribute and,
     * from a command that writes several files, the file.
     *
     * An import also answers here for every other way a structure file in an
     * archive can fail, so an archive refusal always has this one shape: a file
     * that cannot be read, does not parse, or is refused by the archive content
     * check, and a blocked tag or an invalid component reference. Those name no
     * node or attribute, so both are optional; `reason` says which check failed
     * (default `unsafe_value`, the attribute gate's), and `value` carries the
     * offending tag or reference.
     *
     * @param array $failure what the verifier returned; `file`, `reason` and
     *                       `value` are optional, and so are `node` and
     *                       `attribute` when no single attribute is at fault
     */
    function qs_unsafe_structure_param_response(array $failure): ApiResponse {
        $where = $failure['file'] ?? null;
        if (isset($failure['node'])) {
            $where = $where === null ? "Node {$failure['node']}" : "{$where}, node {$failure['node']}";
        }
        $error = [
            'field'  => 'structure',
            'reason' => $failure['reason'] ?? 'unsafe_value',
        ];
        foreach (['node', 'attribute', 'value', 'file'] as $key) {
            // A node that is none has no attribute at fault: '' names the node itself.
            if (isset($failure[$key]) && !($key === 'attribute' && $failure[$key] === '')) {
                $error[$key] = $failure[$key];
            }
        }
        return ApiResponse::create(400, 'validation.unsafe_param')
            ->withMessage($where === null ? $failure['message'] : "{$where}: {$failure['message']}")
            ->withErrors([$error]);
    }
}
