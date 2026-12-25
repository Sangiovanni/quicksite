<?php
/**
 * Component references — the single application point.
 *
 * A page/menu/footer node may say `{"component": "lang-switch"}`. That name is
 * stored PROJECT DATA: an author writes it, nothing outside this file decides
 * what it is allowed to be, and several readers turn it into a filesystem path.
 *
 * A reference has two halves and this file owns both: WHICH FILE the name
 * points at (`qs_resolve_component_path`, and the charset rule under it) and
 * HOW THE `data` MAP BINDS to the slots that file leaves open
 * (`qs_resolve_component_placeholders`). Every reader needs both, and each
 * half had been copied per reader until it was collected here. So is WHAT THE
 * SLOTS ARE (`qs_component_variables`): every command that lists a component's
 * slots or fills them reads them there.
 *
 * WHY A SHARED FUNCTION FILE. Ten call sites resolve a component reference —
 * the `/p/<id>/` renderer, the JSON→PHP compiler, and eight commands. Before
 * this file each one concatenated the name into a path on its own, so `../`
 * walked out of `templates/model/json/components/` and reached any `.json` the
 * process could read, INCLUDING ANOTHER PROJECT'S. Where the
 * out-of-jail file happened to be component-shaped, its full content rendered
 * into the preview HTML and compiled into the built site. Three commands did
 * carry a jail, but each carried its OWN copy of a near-identical regex and two
 * of the three disagreed about whether an underscore was legal.
 *
 * One rule, one resolver, every reader.
 *
 * THE RULE (RegexPatterns::component_name): a reference starts with a letter,
 * then letters, digits, hyphens and underscores, up to 64 characters. It is not
 * a path — no separators, no dots, no traversal, nothing that names a directory.
 * This is not a new restriction: it is the rule getComponent and
 * addComponentToNode already enforced on write, promoted to the read side so
 * both agree. Every component file on disk, every reference stored in every
 * project, and every reference the shipped workflows write already satisfies it,
 * and no project nests components in a subdirectory.
 *
 * A REFERENCE IS REFUSED, NOT REPAIRED. There is no rewriting of `../menu` that
 * means anything as a component name, so a malformed reference is dropped and
 * the reader reports "not found" — the same treatment the tag gate beside it
 * already gives a blocked tag ("an identifier from project data
 * never becomes code").
 *
 * WHY `src/functions/` AND NOT `utilsManagement.php`. Same reason as
 * projectLanguage.php and aliasRouting.php: the renderer is on the request path
 * of every preview render and does not require utilsManagement.php, and pulling
 * that file in for one predicate would put its whole dependency tail there. This
 * file has two dependencies — the pattern registry and the tag registry (which
 * attributes are translated) — and nothing else.
 *
 * It does NOT travel into a build: a built site serves COMPILED pages, so
 * neither the renderer nor the compiler ships, and no compiled page resolves a
 * component reference at request time.
 */

require_once __DIR__ . '/../classes/RegexPatterns.php';
require_once __DIR__ . '/../classes/TagRegistry.php';

if (!function_exists('qs_is_valid_component_reference')) {
    /**
     * Is this a legal component reference?
     *
     * Deliberately accepts `mixed`: a stored node can carry anything JSON can
     * express, and `{"component": ["x"]}` used to reach a path concatenation
     * as the string "Array". A non-string is not a reference.
     *
     * @param mixed $reference the raw `component` value from a node or request
     * @return bool
     */
    function qs_is_valid_component_reference($reference): bool {
        if (!is_string($reference) || $reference === '') {
            return false;
        }
        return RegexPatterns::match('component_name', $reference);
    }
}

if (!function_exists('qs_resolve_component_path')) {
    /**
     * Resolve a component reference to the file that holds it.
     *
     * Returns the path only when the reference is legal AND the file exists
     * AND the resolved file really sits inside the given components directory.
     * Otherwise null — the caller reports "not found" and carries on.
     *
     * The realpath containment check is the second layer. The charset rule
     * already makes traversal unexpressible; containment is what keeps that
     * true if the rule is ever loosened, and it is what catches a reparse
     * point placed inside the components directory itself.
     *
     * @param mixed  $reference     the raw `component` value
     * @param string $componentsDir directory holding the project's components
     * @return string|null absolute path to the component file, or null
     */
    function qs_resolve_component_path($reference, string $componentsDir): ?string {
        if (!qs_is_valid_component_reference($reference)) {
            return null;
        }

        $candidate = rtrim($componentsDir, "/\\") . '/' . $reference . '.json';
        if (!is_file($candidate)) {
            return null;
        }

        $realFile = realpath($candidate);
        $realDir  = realpath($componentsDir);
        if ($realFile === false || $realDir === false) {
            return null;
        }

        $realFile = str_replace('\\', '/', $realFile);
        $realDir  = rtrim(str_replace('\\', '/', $realDir), '/') . '/';
        if (strpos($realFile, $realDir) !== 0) {
            return null;
        }

        return $realFile;
    }
}

if (!function_exists('qs_component_reference_error')) {
    /**
     * The validation-error shape a command reports for a bad reference.
     *
     * Shared so the eight commands that validate a reference all answer with
     * the same field, reason and description instead of eight phrasings.
     *
     * @param string $field the request field the reference arrived in
     * @param mixed  $value what arrived
     * @return array
     */
    function qs_component_reference_error(string $field, $value): array {
        return [
            'field'    => $field,
            'value'    => is_string($value) ? $value : gettype($value),
            'reason'   => 'invalid_component_reference',
            'expected' => RegexPatterns::getDescription('component_name'),
        ];
    }
}

if (!function_exists('qs_resolve_component_placeholders')) {
    /**
     * Bind one `{{slot}}` string against a component reference's `data` map.
     *
     * The second half of what a component reference means. `{"component":
     * "menu-link", "data": {"imgClass": "menu-icon"}}` names a file (resolved
     * above) AND supplies values for the slots that file leaves open. This is
     * the substitution every reader of a component performs, in one spelling.
     *
     * WHY IT IS HERE AND NOT COPIED AGAIN. Four near-identical
     * `preg_replace_callback` calls existed before this function:
     * JsonToHtmlRenderer::processComponentTemplate, the compiler's method of
     * the same name, and the structure walkers in getSnippet and getComponent.
     * They did not agree — the compiler alone refused a `{{$var}}` slot, and
     * the two commands alone refused a hyphenated one — so the same component
     * could bind in a preview and not in a build. The CSS extractor needed the
     * same substitution and would have made it five, which is what this file
     * exists to prevent.
     *
     * THE RULE: `{{name}}` or `{{$name}}`, where name is letters, digits,
     * underscores and hyphens. Hyphens are deliberate — a slot may be called
     * `alt-logo`. Nothing else is a slot: `{{call:…}}` (event syntax),
     * `{{param:…}}` / `{{resolved:…}}` (request-time values) and
     * `{{__current_page;lang=en}}` (system placeholders) all carry characters
     * outside the rule and are left untouched for the reader that owns them.
     *
     * WHICH KEY BINDS. `{{name}}` reads the data key `name`. `{{$name}}` reads
     * the key `$name`, and when the data has no such key, the key `name`: the
     * two spellings name one slot, so a reference whose data says `"name": …`
     * fills a component written either way (the Create Website prompts once
     * taught `{{$name}}` slots with dollar-less data, and every site made from
     * them binds with no change to its files). The key with the dollar wins
     * when both are there, so data the panel wrote under the slot's own name
     * (`$name`) keeps meaning what it meant. No key is reserved: a
     * `{{$__name}}` reads the author's own `__name` key, and is never filled as
     * a system placeholder, which carries no dollar.
     *
     * A MISSING SLOT KEEPS ITS PLACEHOLDER, verbatim — the behaviour every
     * copy already had. The caller decides what an unbound slot means; a
     * renderer prints it, and the CSS extractor drops it, because a class name
     * containing braces cannot match a rule.
     *
     * A SLOT GIVEN A VALUE THAT IS NO TEXT NEVER SHOWS ITS PLACEHOLDER. A number
     * is drawn as itself. A null, a list or an object draws nothing. Neither does
     * a yes or a no where words are drawn, a text or an attribute that holds one;
     * in any other attribute a yes is "1" and a no is empty, so `required` and
     * its like are written or left out. What drew nothing is said in the log.
     *
     * @param string $template a single string from a component structure
     * @param array  $data     the referencing node's `data` map
     * @param string $place    where the string stands: `textKey`, an attribute's name, '' when not known
     * @return string the same string with every bound slot substituted
     */
    function qs_resolve_component_placeholders(string $template, array $data, ?callable $onBind = null, string $place = ''): string {
        if ($data === [] || strpos($template, '{{') === false) {
            return $template;
        }

        return preg_replace_callback(
            '/\{\{(\$?[\w-]+)\}\}/',
            static function (array $matches) use ($data, $onBind, $place): string {
                $name = qs_component_slot_key($matches[1], $data);
                if ($name === null) {
                    return $matches[0];
                }
                if ($onBind !== null) {
                    $onBind($name);
                }
                $value = $data[$name];
                if (is_scalar($value) && !(is_bool($value) && qs_component_place_holds_words($place))) {
                    return (string) $value;
                }
                qs_component_slot_drew_nothing($name, $value);
                return '';
            },
            $template
        );
    }

    /** The key of the data a slot's name reads (WHICH KEY BINDS, above), or null when the data gives it none. */
    function qs_component_slot_key(string $name, array $data): ?string {
        if (!array_key_exists($name, $data) && $name[0] === '$') {
            $name = substr($name, 1);
        }
        return array_key_exists($name, $data) ? $name : null;
    }

    /** Whether words are drawn at a place of a component: its text, or an attribute whose value can be a translation key. */
    function qs_component_place_holds_words(string $place): bool {
        return $place === 'textKey' || in_array($place, TagRegistry::TRANSLATABLE_ATTRIBUTES, true);
    }

    /** Says in the log, once a request, that a slot was given what cannot be drawn. */
    function qs_component_slot_drew_nothing(string $slot, mixed $value): void {
        static $said = [];
        $kind = get_debug_type($value);
        if (!isset($said["$slot $kind"])) {
            $said["$slot $kind"] = true;
            error_log("Component data: '{$slot}' is neither a text nor a number ({$kind}): nothing is drawn for it.");
        }
    }
}

/**
 * Bind a component tree without reading any value the replacement brings in.
 *
 * What a slot alone is given keeps its kind in two places. In the data of a nested component it goes on as it is, for
 * the slot it reaches there to be judged where it is drawn. Where words are drawn, a number is marked as a raw text:
 * without the mark it would be looked for among the translations.
 *
 * @param string $place where $template stands (qs_resolve_component_placeholders()), or QS_COMPONENT_CALL_DATA
 */
function qs_bind_component_template($template, array $data, ?callable $onBind = null, string $place = '')
{
    if (is_string($template)) {
        if (preg_match('/^\{\{(\$?[\w-]+)\}\}$/D', $template, $slot) === 1 && ($name = qs_component_slot_key($slot[1], $data)) !== null && !is_string($data[$name])) {
            if ($place === QS_COMPONENT_CALL_DATA || (!is_bool($data[$name]) && is_scalar($data[$name]) && qs_component_place_holds_words($place))) {
                if ($onBind !== null) {
                    $onBind($name);
                }
                return $place === QS_COMPONENT_CALL_DATA ? $data[$name] : '__RAW__' . $data[$name];
            }
        }
        return qs_resolve_component_placeholders($template, $data, $onBind, $place);
    }
    if (is_array($template)) {
        $isCall = isset($template['component']);
        foreach ($template as $key => &$value) {
            $value = qs_bind_component_template($value, $data, $onBind,
                $place === QS_COMPONENT_CALL_DATA || ($isCall && $key === 'data') ? QS_COMPONENT_CALL_DATA : (string) $key);
        }
        unset($value);
    }
    return $template;
}

/** Where a string of a component stands: in the data it gives a component of its own. */
const QS_COMPONENT_CALL_DATA = 'component data';

if (!function_exists('qs_component_is_lone_slot')) {
    /**
     * Is a text node's key one slot alone, `{{name}}` or `{{$name}}`, by the binder's rule
     * (qs_resolve_component_placeholders(): letters, digits, underscores and hyphens)?
     *
     * Such a text is a slot nothing filled: it is no translation key, and every reader
     * shows it as written: the renderer (renderTextNode()), the compiler
     * (compileTextNode()), so a served page and a build print the same, and the site-keys
     * reader, which names no key for it.
     *
     * Its end is `$` without `D`, as the renderer's own test had it: a text an author
     * wrote, which may end with a line break and is printed with it
     * (`DESIGN_DECISIONS.md`, *Every validator in the engine ends at the true end of the
     * string…*, its text node's variable placeholder).
     *
     * The workflow resolver asks it too (WorkflowManager::placeholderKept()): in a step that writes
     * into a component, a placeholder of this shape is the component's slot, left as written for a
     * page's call to fill, where any other placeholder is the run's own.
     */
    function qs_component_is_lone_slot(string $text): bool {
        return preg_match('/^\{\{\$?[\w-]+\}\}$/', $text) === 1;
    }
}

if (!function_exists('qs_component_call_params')) {
    /**
     * A placed component's root with the call's own `params` merged in: THE ONE MERGE. The
     * renderer (a served page), the compiler (a build) and the site-keys reader call it, so a
     * class given where a page calls a component reaches a build as it reaches a preview.
     *
     * `{"component": "card", "data": {…}, "params": {"class": "extra"}}`: the call's `params` are
     * this instance's own attributes on the component's root (an extra class, a style, an id, the
     * hidden list template's `data-list-template`). They are merged once the slots are bound, so a
     * call's value is never read as a slot:
     *   - `class`: the root's tokens, then the call's, each once, in that order;
     *   - `style`: the root's declarations, then the call's, joined by `; `;
     *   - any other name: the call's value wins over the root's.
     *
     * Merged into whatever root the component has: a root that is another call passes them on to
     * that call's own root; a text or a list root shows none, on every surface. Each surface then
     * writes the merged params by its own attribute rules, as it writes the root's own.
     *
     * @param mixed $root   the component's structure, its slots bound
     * @param mixed $params the call's `params`
     * @return mixed the root, the call's params merged in
     */
    function qs_component_call_params($root, $params) {
        if (!is_array($params) || $params === [] || !is_array($root)) {
            return $root;
        }
        if (!isset($root['params']) || !is_array($root['params'])) {
            $root['params'] = [];
        }
        foreach ($params as $name => $value) {
            if ($name === 'class' && isset($root['params']['class']) && $root['params']['class'] !== '') {
                $merged = [];
                foreach (array_merge(preg_split('/\s+/', trim((string) $root['params']['class'])), preg_split('/\s+/', trim((string) $value))) as $token) {
                    if ($token !== '' && !in_array($token, $merged, true)) {
                        $merged[] = $token;
                    }
                }
                $root['params']['class'] = implode(' ', $merged);
            } elseif ($name === 'style' && isset($root['params']['style']) && $root['params']['style'] !== '') {
                $root['params']['style'] = rtrim(trim((string) $root['params']['style']), ';') . '; ' . ltrim(trim((string) $value), ';');
            } else {
                $root['params'][$name] = $value;
            }
        }
        return $root;
    }
}

if (!function_exists('qs_component_enum_data')) {
    /**
     * A placed component's data with its enums chosen: THE ONE CHOOSER of an enum's option.
     * For each enum of the component (`__enums__` on its root node: a variable, the data
     * key it reads its choice from, `source`, its options, `map`, and an optional
     * `default`), the variable gets the option the data names when the map holds it, else
     * the default's, else the map's first. An enum with no source or no options sets
     * nothing. The renderer and the compiler choose by it, so a page and its build draw
     * the same option; the site-keys reader too, so a key an option names counts where a
     * page shows it.
     *
     * A choice or a source that cannot name an option (a list, an object) chooses the
     * default; a default the map does not hold gives nothing (null).
     *
     * @param array       $enums         the component's `__enums__`
     * @param array       $data          the placement's data
     * @param string|null $componentName for the log line an unknown choice leaves; null leaves none
     * @return array the data, each enum's variable set
     */
    function qs_component_enum_data(array $enums, array $data, ?string $componentName = null, ?callable $defer = null): array {
        foreach ($enums as $variable => $enum) {
            if (!is_array($enum) || !isset($enum['source'], $enum['map']) || !is_array($enum['map']) || $enum['map'] === []) {
                continue;
            }
            $map = $enum['map'];
            $chosen = is_scalar($enum['source']) ? ($data[$enum['source']] ?? null) : null;
            $chosen = is_float($chosen) ? (string) $chosen : $chosen;   // a fraction names no option by its whole part
            $default = $enum['default'] ?? array_key_first($map);
            $deferred = $defer === null ? null : $defer($variable, $chosen, $map, $default);
            if ($deferred !== null) {
                $data[$variable] = $deferred;
                continue;
            }
            if (!is_scalar($chosen) || !isset($map[$chosen])) {
                if ($chosen !== null && $componentName !== null) {
                    error_log("Component '{$componentName}': enum '{$variable}' has unknown key '"
                        . (is_scalar($chosen) ? $chosen : gettype($chosen)) . "', using default '"
                        . (is_scalar($default) ? $default : gettype($default)) . "'");
                }
                $chosen = $default;
            }
            $data[$variable] = is_scalar($chosen) || $chosen === null ? ($map[$chosen] ?? null) : null;
        }
        return $data;
    }
}

if (!function_exists('qs_component_variables')) {
    /**
     * The slots a component leaves open, each with its type: the one reader of them.
     * addComponentToNode makes a text slot's key, editComponentToNode lets only a param
     * change (both answer qs_component_variable_answer()), insertSnippet copies a text
     * slot's key, and listComponents and getComponent list them
     * (qs_component_variable_list()).
     *
     * $structure is a component as stored, one node or a list of nodes (editStructure
     * accepts either), or one of its nodes. A `{{name}}` is a slot, the first one found
     * deciding, in this order in each node: its params, its textKey, its data, its
     * children.
     * - In a param: a text slot ("textKey": its value is a translation key) when the
     *   attribute is translatable (TagRegistry::TRANSLATABLE_ATTRIBUTES), else a "param";
     *   paramName is the attribute and parentTag the node's tag.
     * - In a textKey: a text slot.
     * - In the data of a nested component call (`"key": "{{name}}"`): the slot that
     *   component gives `key`, with its `$` or without it, read from its file (its type,
     *   paramName and parentTag); a "param" when `key` is what one of its choices is read
     *   from; a text slot when the file cannot be read, gives `key` no slot, or sits more than
     *   ten calls deep or inside a call of itself.
     *
     * Left out: system placeholders (starting with __, e.g. __current_page) and
     * placeholders with parameters (containing ;), which are fixed values.
     *
     * @param mixed       $structure     a component structure, or one of its nodes
     * @param array       $variables     the slots found so far, by name (first found wins)
     * @param string|null $componentsDir where a nested call's component is read; the
     *                                   project's components folder when null
     * @return array name => [name, type, paramName, parentTag]
     */
    function qs_component_variables($structure, array &$variables = [], ?string $componentsDir = null): array {
        if ($componentsDir === null && defined('PROJECT_PATH')) {
            $componentsDir = PROJECT_PATH . '/templates/model/json/components';
        }
        qs_component_slots_walk($structure, $variables, $componentsDir, []);
        return $variables;
    }
}

if (!function_exists('qs_component_fields')) {
    /**
     * What a call may give a component: `slots`, those it leaves open (qs_component_variables()), less the ones its own
     * choices fill; `sources`, the names its choices are read from (`__enums__`), each with the option taken when the
     * call gives none. addComponentToNode and editComponentToNode ask it, and qs_component_field_key() for each name.
     *
     * @param mixed $structure a component structure as stored
     * @return array{slots: array<string, array>, sources: array<string, int|string|null>}
     */
    function qs_component_fields($structure): array {
        $slots = [];
        qs_component_variables($structure, $slots);
        $sources = [];
        $enums = is_array($structure) ? ($structure['__enums__'] ?? []) : [];
        foreach (is_array($enums) ? $enums : [] as $name => $enum) {
            if (!is_array($enum) || !is_scalar($enum['source'] ?? null) || !is_array($enum['map'] ?? null)) {
                continue;
            }
            unset($slots[$name]);
            $sources[$enum['source']] ??= $enum['default'] ?? array_key_first($enum['map']);
        }
        return ['slots' => $slots, 'sources' => $sources];
    }

    /**
     * The key a name is stored under in a call's data, or null when the component takes no such name: a slot, named with
     * its `$` or without it, or the source of a choice, as it is. The slot's own name is the key, or the one the call
     * holds already without the `$`, which the slot reads too.
     *
     * @param array{slots: array, sources: array} $fields  qs_component_fields()
     * @param array                               $current the call's data as it stands
     */
    function qs_component_field_key(string $name, array $fields, array $current = []): ?string {
        if (isset($fields['slots'][$name]) || array_key_exists($name, $fields['sources'])) {
            $key = $name;
        } else {
            $key = $name !== '' && $name[0] === '$' ? substr($name, 1) : '$' . $name;
            if (!isset($fields['slots'][$key])) {
                return null;
            }
        }
        $bare = ltrim($key, '$');
        return isset($fields['slots'][$key]) && $key !== $bare && !array_key_exists($key, $current) && array_key_exists($bare, $current) ? $bare : $key;
    }

    /** What both commands answer for a name the component does not take. */
    function qs_component_field_error(string $name, string $component): array {
        return ['field' => "data.{$name}", 'reason' => 'unknown_variable',
            'message' => "Variable '{$name}' does not exist in component '{$component}'"];
    }
}

if (!function_exists('qs_component_slots_walk')) {
    /**
     * qs_component_variables()'s walk. $reading holds the component files the walk is
     * inside of, read for a nested call: a call of one of them ends there.
     */
    function qs_component_slots_walk($node, array &$variables, ?string $componentsDir, array $reading): void {
        if (!is_array($node)) {
            return;
        }
        if (array_is_list($node)) {
            // A structure stored as a list of nodes.
            foreach ($node as $child) {
                qs_component_slots_walk($child, $variables, $componentsDir, $reading);
            }
            return;
        }

        if (isset($node['params']) && is_array($node['params'])) {
            foreach ($node['params'] as $paramName => $value) {
                foreach (qs_component_slot_names($value) as $name) {
                    if (!isset($variables[$name])) {
                        $type = in_array($paramName, TagRegistry::TRANSLATABLE_ATTRIBUTES, true) ? 'textKey' : 'param';
                        $variables[$name] = ['name' => $name, 'type' => $type, 'paramName' => $paramName,
                            'parentTag' => $node['tag'] ?? null];
                    }
                }
            }
        }

        if (isset($node['textKey']) && is_string($node['textKey'])) {
            foreach (qs_component_slot_names($node['textKey']) as $name) {
                if (!isset($variables[$name])) {
                    $variables[$name] = ['name' => $name, 'type' => 'textKey', 'paramName' => null, 'parentTag' => null];
                }
            }
        }

        if (isset($node['data']) && is_array($node['data'])) {
            $called = null; // the slots of the component this node calls, read once
            foreach ($node['data'] as $key => $value) {
                foreach (qs_component_slot_names($value) as $name) {
                    if (isset($variables[$name])) {
                        continue;
                    }
                    $called ??= qs_component_called_slots($node['component'] ?? null, $componentsDir, $reading);
                    $slot = $called[$key] ?? $called['$' . $key] ?? null;   // `{{$href}}` reads `href` too
                    $variables[$name] = $slot === null
                        ? ['name' => $name, 'type' => 'textKey', 'paramName' => null, 'parentTag' => null]
                        : ['name' => $name, 'type' => $slot['type'], 'paramName' => $slot['paramName'],
                            'parentTag' => $slot['parentTag']];
                }
            }
        }

        if (isset($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as $child) {
                qs_component_slots_walk($child, $variables, $componentsDir, $reading);
            }
        }
    }
}

if (!function_exists('qs_component_slot_names')) {
    /**
     * The slot names a value holds: each `{{name}}` that is neither a system placeholder
     * (starting with __) nor one with parameters (containing ;). None for a value that is
     * not a string.
     *
     * @param mixed $value
     * @return string[]
     */
    function qs_component_slot_names($value): array {
        if (!is_string($value) || !preg_match_all('/\{\{([^}]+)\}\}/', $value, $matches)) {
            return [];
        }
        return array_values(array_filter($matches[1], static function (string $name): bool {
            return !str_starts_with($name, '__') && strpos($name, ';') === false;
        }));
    }
}

if (!function_exists('qs_component_called_slots')) {
    /**
     * The slots of the component a nested call names, and what its choices are read from, each a
     * param, read from its file: none when the
     * reference resolves to no file (qs_resolve_component_path()), the file is not a
     * structure, the walk is already inside that file, or ten files deep.
     *
     * @param mixed $reference the call's `component` value
     * @return array name => [name, type, paramName, parentTag]
     */
    function qs_component_called_slots($reference, ?string $componentsDir, array $reading): array {
        if ($componentsDir === null || count($reading) >= 10) {
            return [];
        }
        $path = qs_resolve_component_path($reference, $componentsDir);
        if ($path === null || in_array($path, $reading, true)) {
            return [];
        }
        $structure = json_decode((string)@file_get_contents($path), true);
        if (!is_array($structure)) {
            return [];
        }
        $slots = [];
        $reading[] = $path;
        qs_component_slots_walk($structure, $slots, $componentsDir, $reading);
        foreach (is_array($structure['__enums__'] ?? null) ? $structure['__enums__'] : [] as $enum) {
            if (is_array($enum) && is_scalar($enum['source'] ?? null) && is_array($enum['map'] ?? null)) {
                $slots[$enum['source']] ??= ['name' => (string) $enum['source'], 'type' => 'param', 'paramName' => null, 'parentTag' => null];
            }
        }
        return $slots;
    }
}

if (!function_exists('qs_component_variable_answer')) {
    /**
     * The slots as addComponentToNode and editComponentToNode answer them, in the order
     * found: name, type and paramName.
     *
     * @param array $variables qs_component_variables()'s answer
     * @return array
     */
    function qs_component_variable_answer(array $variables): array {
        $answer = [];
        foreach ($variables as $slot) {
            $answer[] = ['name' => $slot['name'], 'type' => $slot['type'], 'paramName' => $slot['paramName']];
        }
        return $answer;
    }
}

if (!function_exists('qs_component_variable_list')) {
    /**
     * The slots as listComponents and getComponent answer them: name and type, and for a
     * param its paramName and parentTag (the panel offers the asset picker from them), in
     * the order found. A component's `__enums__` (on its root node) resolves some slots
     * itself: those are left out, and each enum's source is listed instead, once, as
     * type "enum" with its options and its default.
     *
     * @param mixed       $structure     a component structure as stored
     * @param string|null $componentsDir see qs_component_variables()
     * @return array
     */
    function qs_component_variable_list($structure, ?string $componentsDir = null): array {
        $slots = [];
        qs_component_variables($structure, $slots, $componentsDir);

        $derived = [];
        $sources = [];
        $enums = is_array($structure) ? ($structure['__enums__'] ?? []) : [];
        foreach (is_array($enums) ? $enums : [] as $name => $enum) {
            if (!is_array($enum) || !isset($enum['source']) || !isset($enum['map']) || !is_array($enum['map'])) {
                continue;
            }
            $derived[] = $name;
            $options = array_keys($enum['map']);
            if (!isset($sources[$enum['source']])) {
                $sources[$enum['source']] = [
                    'name'    => $enum['source'],
                    'type'    => 'enum',
                    'options' => $options,
                    'default' => $enum['default'] ?? ($options[0] ?? null),
                ];
            }
        }

        $list = [];
        foreach ($slots as $slot) {
            if (in_array($slot['name'], $derived, true)) {
                continue;
            }
            $entry = ['name' => $slot['name'], 'type' => $slot['type']];
            if ($slot['type'] === 'param') {
                $entry['paramName'] = $slot['paramName'];
                $entry['parentTag'] = $slot['parentTag'];
            }
            $list[] = $entry;
        }
        foreach ($sources as $source) {
            $list[] = $source;
        }
        return $list;
    }
}

if (!function_exists('qs_component_placements')) {
    /**
     * THE ONE WALK OF A STRUCTURE'S COMPONENT PLACEMENTS: every `{"component": …}` node,
     * with its node id as NodeNavigator numbers it (the id deleteNode and getStructure
     * take), in the order of the page.
     *
     * Every reader of "where is a component placed" reads it: findComponentUsages and
     * deleteComponent's refusal to delete a component in use (through
     * qs_component_usages()), and the order components can be deleted in
     * (qs_components_called(), listComponents' `removal_order`). So what counts as a use
     * is one answer.
     *
     * It walks `children`, the nodes a page shows, as the renderer does. A node's `slots`
     * are not walked: no render path draws them, and the commands that would act on a
     * placement there cannot take a slot's node id. The root is read as NodeNavigator
     * reads it: a list is a run of nodes (`0`, `1`…), any other array one node (`0`), its
     * keys whatever they are. A list found where a node should be is no node, as
     * NodeNavigator numbers none inside it.
     *
     * @param mixed $structure a stored structure: a node, or a list of nodes
     * @return list<array{id: string, component: mixed, repeated: bool}>
     */
    function qs_component_placements($structure): array {
        $found = [];
        $walk = static function ($node, string $id, bool $repeated = false) use (&$walk, &$found): void {
            if (!is_array($node) || ($node !== [] && array_is_list($node))) {
                return;
            }
            $repeated = $repeated || isset($node['repeat']);
            if (isset($node['component'])) {
                $found[] = ['id' => $id, 'component' => $node['component'], 'repeated' => $repeated];
            }
            if (isset($node['children']) && is_array($node['children'])) {
                foreach ($node['children'] as $index => $child) {
                    $walk($child, $id . '.' . $index, $repeated);
                }
            }
        };
        if (!is_array($structure)) {
            return [];
        }
        if (array_is_list($structure)) {
            foreach ($structure as $index => $node) {
                $walk($node, (string) $index);
            }
        } else {
            $walk($structure, '0');
        }
        return $found;
    }
}

if (!function_exists('qs_component_usages')) {
    /**
     * Where a project places a component (qs_component_placements()): its menu, its
     * footer, each page (named by its route, as every page command takes it) and every
     * other component, each with the node ids of its placements and their count. A
     * structure file that cannot be read or parsed places nothing.
     *
     * findComponentUsages answers it; the component deletion rule reads it to
     * refuse deleting a component another component uses.
     *
     * @return array{pages: list<array>, menu: ?array, footer: ?array, components: list<array>}
     */
    function qs_component_usages(string $projectPath, string $componentName): array {
        require_once __DIR__ . '/utilsManagement.php'; // scanAllPageJsonFiles()
        $json = $projectPath . '/templates/model/json';
        $locations = static function (string $file, int &$repeatCount = 0) use ($componentName): array {
            $structure = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
            $ids = [];
            foreach (qs_component_placements($structure) as $placement) {
                if ($placement['component'] === $componentName) {
                    $ids[] = $placement['id'];
                    $repeatCount += (int) $placement['repeated'];
                }
            }
            return $ids;
        };
        $entry = static function (array $named, string $type, array $ids): array {
            return $named + ['type' => $type, 'locations' => $ids, 'count' => count($ids)];
        };

        $usages = ['pages' => [], 'menu' => null, 'footer' => null, 'components' => []];
        foreach (['menu', 'footer'] as $part) {
            $ids = $locations("$json/$part.json");
            if ($ids !== []) {
                $usages[$part] = $entry([], $part, $ids);
            }
        }

        // The pages in the order a folder lists its entries, folder by folder (scandir()'s,
        // on every system), whatever order the file system hands them in.
        $pagesDir = str_replace('\\', '/', $json . '/pages');
        $pages = scanAllPageJsonFiles($projectPath);
        $segments = static fn(array $page): array => explode('/', substr(str_replace('\\', '/', $page['path']), strlen($pagesDir) + 1));
        usort($pages, static function (array $a, array $b) use ($segments): int {
            $x = $segments($a);
            $y = $segments($b);
            for ($i = 0, $n = min(count($x), count($y)); $i < $n; $i++) {
                if (($c = strcmp($x[$i], $y[$i])) !== 0) {
                    return $c;
                }
            }
            return count($x) <=> count($y);
        });
        foreach ($pages as $page) {
            $repeatCount = 0;
            $ids = $locations($page['path'], $repeatCount);
            if ($ids !== []) {
                $usage = $entry(['name' => $page['route']], 'page', $ids);
                if ($repeatCount > 0) {
                    $usage['repeat_count'] = $repeatCount;
                }
                $usages['pages'][] = $usage;
            }
        }

        foreach (glob($json . '/components/*.json') ?: [] as $file) {
            $other = basename($file, '.json');
            if ($other === $componentName) {
                continue;
            }
            $ids = $locations($file);
            if ($ids !== []) {
                $usages['components'][] = $entry(['name' => $other], 'component', $ids);
            }
        }
        return $usages;
    }
}

if (!function_exists('qs_delete_component')) {
    /**
     * Delete a validated component name, refusing component references and warning about page parts.
     */
    function qs_delete_component(string $projectPath, string $name): ApiResponse {
        $file = $projectPath . '/templates/model/json/components/' . $name . '.json';
        if (!file_exists($file)) {
            return ApiResponse::create(404, 'file.not_found')
                ->withMessage("Component '{$name}' does not exist");
        }

        require_once __DIR__ . '/nodeParamPolicy.php';
        require_once __DIR__ . '/repeatPolicy.php';
        $error = qs_repeat_component_change_error($projectPath, [$name => null]);
        if ($error !== null) {
            return qs_unsafe_structure_param_response($error);
        }

        $usages = qs_component_usages($projectPath, $name);
        if (!empty($usages['components'])) {
            return ApiResponse::create(400, 'operation.denied')
                ->withMessage("Cannot delete component '{$name}': used by other components")
                ->withData([
                    'component' => $name,
                    'used_by_components' => array_column($usages['components'], 'name'),
                    'hint' => 'Remove references from these components first'
                ]);
        }

        $warnings = [];
        if (!empty($usages['pages'])) {
            $warnings[] = 'Used in ' . count($usages['pages']) . ' page(s): ' . implode(', ', array_column($usages['pages'], 'name'));
        }
        if ($usages['menu']) {
            $warnings[] = 'Used in menu';
        }
        if ($usages['footer']) {
            $warnings[] = 'Used in footer';
        }

        if (!unlink($file)) {
            return ApiResponse::create(500, 'server.file_delete_failed')
                ->withMessage('Failed to delete component file')
                ->withData(['file' => $file]);
        }

        return ApiResponse::create(200, 'operation.success')
            ->withMessage('Component deleted successfully' . ($warnings !== [] ? ' (with warnings)' : ''))
            ->withData([
                'type' => 'component',
                'name' => $name,
                'deleted' => true,
                'warnings' => $warnings ?: null,
                'usages' => $usages
            ]);
    }
}

if (!function_exists('qs_components_called')) {
    /**
     * The components a structure calls (qs_component_placements()), each once, in the
     * order first called.
     *
     * @param mixed $structure
     * @return array
     */
    function qs_components_called($structure): array {
        $called = [];
        foreach (qs_component_placements($structure) as $placement) {
            if (!in_array($placement['component'], $called, true)) {
                $called[] = $placement['component'];
            }
        }
        return $called;
    }
}

if (!function_exists('qs_component_removal_order')) {
    /**
     * The order in which a project's components can be deleted one by one: each
     * component after every component that uses it. `deleteComponent` refuses to delete
     * a component another component uses, so a list read in this order deletes them
     * all in one pass (Fresh Start reads it from `listComponents`' `removal_order`).
     *
     * Deterministic: where nothing forces an order, the components keep the order
     * they are given in. A component's call of itself is no use (the refusal ignores it
     * too), and a name no component of the list carries is ignored. Components that use
     * each other in a cycle, and those only they use, can never be deleted first: they
     * come last, in the order given, and the refusal names who uses each.
     *
     * @param array $usesByName name => the components that component calls
     *                          (qs_components_called()), in the order to keep
     * @return string[] every name, each after every name that uses it
     */
    function qs_component_removal_order(array $usesByName): array {
        $names = array_map('strval', array_keys($usesByName));
        $known = array_flip($names);

        // For each component, the components of the list it uses (itself left out), and
        // how many components of the list use it.
        $uses = [];
        $usedBy = array_fill_keys($names, 0);
        foreach ($names as $name) {
            $uses[$name] = [];
            $called = $usesByName[$name];
            foreach (is_array($called) ? $called : [] as $other) {
                if (!is_string($other) || $other === $name || !isset($known[$other])
                        || in_array($other, $uses[$name], true)) {
                    continue;
                }
                $uses[$name][] = $other;
                $usedBy[$other]++;
            }
        }

        // Take, each time, the first component left that nothing left uses.
        $order = [];
        $left = $names;
        while ($left !== []) {
            $next = null;
            foreach ($left as $i => $name) {
                if ($usedBy[$name] === 0) {
                    $next = $i;
                    break;
                }
            }
            if ($next === null) {
                // Only a cycle is left, with what it uses: in the order given.
                return array_merge($order, array_values($left));
            }
            $name = $left[$next];
            unset($left[$next]);
            $order[] = $name;
            foreach ($uses[$name] as $other) {
                $usedBy[$other]--;
            }
        }
        return $order;
    }
}
