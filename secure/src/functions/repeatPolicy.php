<?php

const QS_REPEAT_MAX_DEPTH = 4;
const QS_REPEAT_MAX_ENTRIES = 4096;
const QS_REPEAT_MAX_HTML_BYTES = 1048576;
const QS_REPEAT_MAX_ANSWER_BYTES = 2097152;
const QS_REPEAT_MAX_PAGE_ANSWER_BYTES = 4194304;

const QS_REPEAT_NAME = '[a-zA-Z_][a-zA-Z0-9_]*';
const QS_ROW_TOKEN = '\{\{(row:[^{}]*)\}\}';

/** Read a repeat reference and decode each literal path segment once. */
function qs_repeat_reference(string $reference, bool $source): ?array
{
    [$head, $tail] = array_pad(explode('/', $reference, 2), 2, null);
    $name = QS_REPEAT_NAME;
    if ($source && preg_match('/^resolved:(' . $name . ')$/D', $head, $match)) {
        $kind = 'resolved';
    } elseif (preg_match('/^row:(' . $name . ')\.(value|key|position)$/D', $head, $match)) {
        $kind = $match[2];
        if ($kind !== 'value' && ($source || $tail !== null)) {
            return null;
        }
    } else {
        return null;
    }
    if ($tail !== null && preg_match('/[{}\x00-\x1f\x7f]|~(?![01])/', $tail)) {
        return null;
    }
    $parts = $tail === null ? [] : array_map(
        static fn(string $part): string => str_replace(['~1', '~0'], ['/', '~'], $part),
        explode('/', $tail)
    );
    return [$kind, $match[1], $parts];
}

const QS_REPEAT_ATTRIBUTES = ['*' => ['title', 'alt', 'aria-label'], 'a' => ['href'], 'img' => ['src']];

/** Whether a tag attribute can receive a row value. */
function qs_repeat_allows_attribute(string $tag, string $name): bool
{
    $name = strtolower($name);
    $tag = strtolower($tag);
    return in_array($name, QS_REPEAT_ATTRIBUTES['*'], true)
        || in_array($name, QS_REPEAT_ATTRIBUTES[$tag] ?? [], true);
}

/** Return the first row reference that cannot be used at this sink. */
function qs_repeat_token_error($value, array $aliases, bool $allowed): ?string
{
    if (is_array($value)) {
        foreach ($value as $key => $child) {
            $error = qs_repeat_token_error($key, $aliases, false)
                ?? qs_repeat_token_error($child, $aliases, false);
            if ($error !== null) {
                return $error;
            }
        }
        return null;
    }
    if (!is_string($value) || !str_contains($value, '{{row:')) {
        return null;
    }
    preg_match_all('/\{\{(row:[^{}]*)(?:\}\}|(?=[{}]|$))/', $value, $matches);
    foreach ($matches[1] as $index => $reference) {
        $parsed = qs_repeat_reference($reference, false);
        if (!$allowed || $parsed === null || !str_ends_with($matches[0][$index], '}}')
            || !isset($aliases[$parsed[1]])) {
            $alias = explode('.', substr($reference, 4), 2)[0];
            return "Row alias '{$alias}' has an invalid or out-of-scope reference here.";
        }
    }
    return null;
}

/** An address uses a whole row value or encodes complete parts after its fixed base. */
function qs_repeat_address_template(string $value): bool
{
    $token = QS_ROW_TOKEN;
    if (preg_match('/^' . $token . '$/D', $value)) {
        return true;
    }
    if (str_contains($value, '\\')) {
        return false;
    }
    $rootRelative = str_starts_with($value, '/') && !str_starts_with($value, '//');
    if (strncasecmp($value, 'https://', 8) === 0) {
        $end = 8 + strcspn($value, '/?#', 8);
        $authority = substr($value, 8, $end - 8);
        if ($authority === '' || str_contains($authority, '{{') || str_contains($authority, '@')
            || preg_match('/[\x00-\x20\x7f]/', $authority) || !parse_url('https://' . $authority, PHP_URL_HOST)) {
            return false;
        }
        $value = substr($value, $end);
    } elseif (!str_starts_with($value, '#') && !$rootRelative) {
        return false;
    }
    $marked = preg_replace('/' . $token . '/', "\x01", $value);
    if (str_contains($marked, '{{')) {
        return false;
    }
    [$base, $fragment] = array_pad(explode('#', $marked, 2), 2, '');
    if (str_contains($fragment, "\x01") && $fragment !== "\x01") {
        if (!$rootRelative) {
            return false;
        }
        // Root-relative templates also support a slot in a complete slash-separated part.
        $base = $marked;
    }
    [$path, $query] = array_pad(explode('?', $base, 2), 2, '');
    foreach (explode('/', $path) as $segment) {
        if (str_contains($segment, "\x01") && $segment !== "\x01") {
            return false;
        }
    }
    foreach (explode('&', $query) as $pair) {
        if (str_contains($pair, "\x01") && !preg_match('/^[^=\x01]+=\x01$/D', $pair)) {
            return false;
        }
    }
    return true;
}

/**
 * Validate the template node and extend scope for its attributes and children. A writer is refused an address form that
 * is never drawn; a stored page holding one ($drawing) is drawn without that address, and the error log says so.
 */
function qs_repeat_node_error(array $node, bool $page, array &$aliases, bool $generated, bool $drawing = false): ?array
{
    $tag = is_string($node['tag'] ?? null) ? strtolower($node['tag']) : '';
    $element = $tag !== '' && !isset($node['textKey']) && !isset($node['component']);
    if (array_key_exists('repeat', $node)) {
        $repeat = $node['repeat'];
        if (!$page || !$element || $generated) {
            return ['repeat', 'A repeat belongs on an authored page element.', 'repeat_element'];
        }
        if (!is_array($repeat) || array_diff_key($repeat, array_flip(['from', 'as', 'key']))
            || !is_string($repeat['from'] ?? null) || !is_string($repeat['as'] ?? null)
            || (array_key_exists('key', $repeat) && !is_string($repeat['key']))) {
            return ['repeat', 'A repeat requires from and as, and accepts a literal string key.', 'repeat_declaration'];
        }
        $source = qs_repeat_reference($repeat['from'], true);
        $alias = $repeat['as'];
        if ($source === null) {
            return ['repeat.from', 'Invalid repeat source.', 'repeat_source'];
        }
        if ($source[0] !== 'resolved' && !isset($aliases[$source[1]])) {
            return ['repeat.from', "Row alias '{$source[1]}' is outside its repeat.", 'repeat_scope'];
        }
        if (!preg_match('/^' . QS_REPEAT_NAME . '$/D', $alias) || isset($aliases[$alias])) {
            return ['repeat.as', "Row alias '{$alias}' is invalid or already in scope.", 'repeat_name'];
        }
        if (count($aliases) >= QS_REPEAT_MAX_DEPTH) {
            return ['repeat', 'A page can nest at most ' . QS_REPEAT_MAX_DEPTH . ' repeats.', 'repeat_depth'];
        }
        $aliases[$alias] = array_key_exists('key', $repeat);
    }
    if ($aliases !== [] && $generated) {
        return ['repeat', 'A repeat cannot contain a generated policy block.', 'repeat_generated'];
    }
    $placement = $aliases !== [] && isset($node['component']);
    if ($placement && isset($node['textKey'])) {
        return ['component', 'A component placement cannot also be a text node.', 'repeat_placement'];
    }
    foreach ($node as $field => $value) {
        if (in_array($field, ['children', 'repeat'], true)) {
            continue;
        }
        // A placement's params and data are checked at the places they reach.
        if ($placement && in_array($field, ['data', 'params'], true)) {
            continue;
        }
        if ($field === 'params' && is_array($value)) {
            foreach ($value as $name => $attribute) {
                $folded = strtolower((string) $name);
                if ($aliases !== [] && ($folded === 'data-state-list'
                    || ($folded === 'id' && in_array(false, $aliases, true)))) {
                    return [(string) $name, 'This attribute cannot be used in a repeating subtree.', $folded === 'id' ? 'repeat_id' : 'repeat_state'];
                }
                $allowed = $element && !$generated && qs_repeat_allows_attribute($tag, (string) $name);
                $error = qs_repeat_token_error($name, $aliases, false)
                    ?? qs_repeat_token_error($attribute, $aliases, $allowed);
                $addressError = $error === null && !$drawing && in_array($folded, ['href', 'src'], true) && is_string($attribute)
                    && str_contains($attribute, '{{row:') && !qs_repeat_address_template($attribute);
                if ($addressError) {
                    $error = 'An address takes a row value as the whole address, or as a whole path segment, query value or fragment after a fixed site-relative path or fixed HTTPS host. A fragment may also stand alone.';
                }
                if ($error !== null) {
                    return [(string) $name, $error, $addressError ? 'repeat_address' : 'repeat_reference'];
                }
            }
        } else {
            $raw = $field === 'textKey' && is_string($value) && str_starts_with($value, '__RAW__');
            $error = qs_repeat_token_error($field, $aliases, false)
                ?? qs_repeat_token_error($value, $aliases, $raw);
            if ($error !== null) {
                return [(string) $field, $error, 'repeat_reference'];
            }
        }
    }
    return null;
}

/** Keep an enum's fixed options until its row is known. */
function qs_repeat_component_data(array $enums, array $data, ?string $name, array &$choices): array
{
    return qs_component_enum_data($enums, $data, $name,
        static function ($variable, $chosen, array $map, $default) use (&$choices): ?string {
            if (!is_string($chosen) || !preg_match('/^' . QS_ROW_TOKEN . '$/D', $chosen, $match)) {
                return null;
            }
            $marker = "\x1e" . bin2hex(random_bytes(8)) . "\x1e";
            $indices = [];
            foreach (array_keys($map) as $index => $key) {
                $indices[$key] = $index;
            }
            $choices[$marker] = [
                'name' => (string) $variable, 'reference' => $match[1], 'indices' => $indices,
                'options' => array_values($map),
                'default' => is_int($default) || is_string($default) ? ($indices[$default] ?? null) : null,
            ];
            return $marker;
        });
}

/** Split a class value into authored strings and deferred enum markers. */
function qs_repeat_enum_fragments(string $value, array $choices): array
{
    if ($choices === [] || !str_contains($value, "\x1e")) {
        return [$value];
    }
    $pattern = implode('|', array_map(static fn(string $marker): string => preg_quote($marker, '/'), array_keys($choices)));
    return preg_split('/(' . $pattern . ')/', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
}

/** Return a deferred enum marker used where the node has no class or text sink. */
function qs_repeat_enum_sink_error($value, array $choices): ?string
{
    if (is_array($value)) {
        foreach ($value as $key => $child) {
            $error = qs_repeat_enum_sink_error($key, $choices) ?? qs_repeat_enum_sink_error($child, $choices);
            if ($error !== null) {
                return $error;
            }
        }
    } elseif (is_string($value)) {
        foreach (qs_repeat_enum_fragments($value, $choices) as $part) {
            if (isset($choices[$part])) {
                return "Row enum '{$choices[$part]['name']}' needs a class or a whole text slot.";
            }
        }
    }
    return null;
}

/** Read component definitions from the same project as the page being checked. */
function qs_repeat_component_reader(string $project): Closure
{
    require_once __DIR__ . '/componentPolicy.php';
    $directory = $project . '/templates/model/json/components';
    return static function (string $name) use ($directory): ?array {
        $path = qs_resolve_component_path($name, $directory);
        $contents = $path === null ? false : @file_get_contents($path);
        $template = $contents === false ? null : json_decode($contents, true);
        return is_array($template) ? $template : null;
    };
}

/** Check the bound root in the caller's row scope, following every nested call. */
function qs_repeat_component_error(array $call, string $path, array $aliases, ?callable $reader, array $stack,
    array $choices): ?array
{
    require_once __DIR__ . '/componentPolicy.php';
    $name = $call['component'];
    $failure = static fn(string $attribute, string $message, string $reason): array =>
        ['node' => $path, 'attribute' => $attribute, 'message' => $message, 'reason' => $reason];
    if (!qs_is_valid_component_reference($name)) {
        return $failure('component', 'A component in a repeat needs a literal component name.', 'repeat_literal');
    }
    if (in_array($name, $stack, true)) {
        return $failure('component', "Component '{$name}' calls itself through a cycle.", 'repeat_cycle');
    }
    if ($reader === null && defined('PROJECT_PATH')) {
        $reader = qs_repeat_component_reader(PROJECT_PATH);
    }
    $template = $reader === null ? null : $reader($name);
    if (!$template || array_is_list($template)) {
        return $failure('component', "Component '{$name}' has no readable root node.", 'repeat_missing');
    }
    if (!isset($template['tag']) && !isset($template['textKey']) && !isset($template['component'])) {
        return $failure('component', "Component '{$name}' has no drawable root node.", 'repeat_root');
    }
    $data = is_array($call['data'] ?? null) ? $call['data'] : [];
    $pending = [];
    foreach ($data as $slot => $value) {
        $error = qs_repeat_token_error($slot, $aliases, false)
            ?? qs_repeat_token_error($value, $aliases, is_string($value));
        if ($error !== null) {
            return $failure("data.{$slot}", "Component '{$name}', slot '{$slot}': {$error}", 'repeat_reference');
        }
        if (is_string($value) && (str_contains($value, '{{row:') || qs_repeat_enum_sink_error($value, $choices) !== null)) {
            $pending[$slot] = true;
        }
    }

    $enums = $template['__enums__'] ?? [];
    unset($template['__enums__']);
    $enumSlots = [];
    if (is_array($enums)) {
        foreach ($enums as $variable => $enum) {
            $source = $enum['source'] ?? null;
            if ((is_string($source) || is_int($source)) && isset($pending[$source])) {
                $value = $data[$source];
                if (!preg_match('/^' . QS_ROW_TOKEN . '$/D', $value)
                    || !is_array($enum['map'] ?? null) || $enum['map'] === []) {
                    return $failure("data.{$source}", "Component '{$name}', enum source '{$source}' needs a whole row value and options.", 'repeat_choice');
                }
                $enumSlots[$variable] = $source;
            }
        }
        $deferred = [];
        $data = qs_repeat_component_data($enums, $data, null, $deferred);
        foreach ($deferred as $choice) {
            $source = $enumSlots[$choice['name']];
            if ($choice['default'] === null) {
                return $failure("data.{$source}", "Component '{$name}', row enum '{$choice['name']}' has an unknown default.", 'repeat_default');
            }
            foreach ($choice['options'] as $option) {
                if (!is_scalar($option) || str_contains((string) $option, '{{')) {
                    return $failure("data.{$source}", "Component '{$name}', row enum '{$choice['name']}' needs literal options.", 'repeat_options');
                }
            }
        }
        $choices += $deferred;
    }
    $params = $call['params'] ?? null;
    if (is_array($params) && is_array($template['params'] ?? null)) {
        $template['params'] = array_diff_key($template['params'], array_diff_key($params, ['class' => true, 'style' => true]));
    }
    $used = [];
    $bound = qs_bind_component_template($template, $data, static function ($slot) use (&$used): void {
        $used[$slot] = true;
    });
    foreach ($enumSlots as $variable => $source) {
        if (!isset($used[$variable])) {
            return $failure("data.{$source}", "Component '{$name}', row enum '{$variable}' does not reach a drawable value.", 'repeat_unused');
        }
        $used[$source] = true;
    }
    foreach (array_diff_key($pending, $used) as $slot => $_) {
        return $failure("data.{$slot}", "Component '{$name}', slot '{$slot}' does not reach a drawable value.", 'repeat_unused');
    }
    $bound = qs_component_call_params($bound, $params);
    $stack[] = $name;
    $error = qs_first_unsafe_node_param($bound, 'root', false, $aliases, false, false, $reader, $stack, $choices);
    if ($error === null) {
        return null;
    }
    $slots = array_keys($pending);
    $slotDescription = $slots === [] ? '' : ' (row slots: ' . implode(', ', $slots) . ')';
    return $failure(
        $slots === [] ? $error['attribute'] : 'data.' . implode(', ', $slots),
        "Component '{$name}'{$slotDescription}, node {$error['node']}, {$error['attribute']}: {$error['message']}",
        $error['reason'] ?? 'repeat_component_target'
    );
}

/** Validate any repeat page that reaches a prospective component definition. */
function qs_repeat_component_change_error(string $project, array $replacements): ?array
{
    require_once __DIR__ . '/utilsManagement.php';
    require_once __DIR__ . '/runtimePlaceholders.php';
    $readStored = qs_repeat_component_reader($project);
    $readComponent = static fn(string $name): ?array =>
        array_key_exists($name, $replacements) ? $replacements[$name] : $readStored($name);
    $dependents = [];
    foreach (glob($project . '/templates/model/json/components/*.json') ?: [] as $file) {
        $name = basename($file, '.json');
        foreach (qs_components_called($readComponent($name)) as $dependency) {
            if (qs_is_valid_component_reference($dependency)) {
                $dependents[$dependency][] = $name;
            }
        }
    }
    $affected = $replacements;
    $queue = array_keys($affected);
    for ($index = 0; $index < count($queue); $index++) {
        foreach ($dependents[$queue[$index]] ?? [] as $dependent) {
            if (!array_key_exists($dependent, $affected)) {
                $affected[$dependent] = null;
                $queue[] = $dependent;
            }
        }
    }
    foreach (scanAllPageJsonFiles($project) as $page) {
        $structure = json_decode((string) @file_get_contents($page['path']), true);
        if (!is_array($structure) || !qs_structure_has_repeat($structure)
            || array_intersect($queue, array_filter(qs_components_called($structure), 'qs_is_valid_component_reference')) === []) {
            continue;
        }
        $failure = qs_first_unsafe_structure_param($structure, true, false, $readComponent);
        if ($failure !== null) {
            return $failure + ['file' => $page['route']];
        }
    }
    return null;
}

/**
 * Read the page's namespace with the position of each source in place of its values.
 * A sign-in step occupies its position but exposes no data.
 */
function qs_repeat_sources(array $configs): array
{
    $flat = $indexed = [];
    foreach ($configs as $index => $config) {
        $names = ($config['kind'] ?? 'data') === 'data' ? ($config['expose'] ?? []) : [];
        $indexed[$index] = array_fill_keys(array_keys((array) $names), $index);
        $flat += $indexed[$index];
    }
    return qs_resolver_namespace(['exposed' => $flat, 'exposedByIndex' => $indexed]);
}

/** Which source supplies a resolved repeat, before following any path into its data. */
function qs_repeat_source_index(array $reference, array $sources): ?int
{
    [, $name, $parts] = $reference;
    $source = $sources[$name] ?? null;
    return is_array($source) ? ($source[$parts[0] ?? ''] ?? null) : $source;
}

/** Find unresolved declarations without contacting a source. */
function qs_repeat_source_warnings(array $structure, string $route): array
{
    require_once __DIR__ . '/resolverRegistry.php';
    $exposed = qs_repeat_sources(qs_resolvers_for_route($route));

    $warnings = [];
    $walk = static function (array $nodes, string $parent = '') use (&$walk, &$warnings, $route, $exposed): void {
        foreach ($nodes as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            $path = $parent === '' ? (string) $index : $parent . '.' . $index;
            if (isset($node['repeat']['from'])) {
                $from = $node['repeat']['from'];
                $reference = qs_repeat_reference($from, true);
                if (($reference[0] ?? null) === 'resolved' && qs_repeat_source_index($reference, $exposed) === null) {
                    $warnings[] = [
                        'route' => $route,
                        'node' => $path,
                        'from' => $from,
                        'message' => "Node {$path} names a repeat source the route does not expose: {$from}.",
                    ];
                }
            }
            if (is_array($node['children'] ?? null)) {
                $walk($node['children'], $path === 'root' ? '' : $path);
            }
        }
    };
    $walk(array_is_list($structure) ? $structure : ['root' => $structure]);
    return $warnings;
}

function qs_repeat_is_page_file(string $path): bool
{
    return str_starts_with($path, 'templates/model/json/pages/');
}
