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

/** A row address is a whole address, or a fixed root-relative path with complete slots. */
function qs_repeat_address_template(string $value): bool
{
    $token = QS_ROW_TOKEN;
    if (preg_match('/^' . $token . '$/D', $value)) {
        return true;
    }
    if (!preg_match('#^/(?![/\\\\])#', $value) || str_contains($value, '\\')) {
        return false;
    }
    $marked = preg_replace('/' . $token . '/', "\x01", $value);
    if (str_contains($marked, '{{')) {
        return false;
    }
    [$path, $query] = array_pad(explode('?', $marked, 2), 2, '');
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
            return ['repeat', 'A repeat belongs on an authored page element.'];
        }
        if (!is_array($repeat) || array_diff_key($repeat, array_flip(['from', 'as', 'key']))
            || !is_string($repeat['from'] ?? null) || !is_string($repeat['as'] ?? null)
            || (array_key_exists('key', $repeat) && !is_string($repeat['key']))) {
            return ['repeat', 'A repeat requires from and as, and accepts a literal string key.'];
        }
        $source = qs_repeat_reference($repeat['from'], true);
        $alias = $repeat['as'];
        if ($source === null) {
            return ['repeat.from', 'Invalid repeat source.'];
        }
        if ($source[0] !== 'resolved' && !isset($aliases[$source[1]])) {
            return ['repeat.from', "Row alias '{$source[1]}' is outside its repeat."];
        }
        if (!preg_match('/^' . QS_REPEAT_NAME . '$/D', $alias) || isset($aliases[$alias])) {
            return ['repeat.as', "Row alias '{$alias}' is invalid or already in scope."];
        }
        if (count($aliases) >= QS_REPEAT_MAX_DEPTH) {
            return ['repeat', 'A page can nest at most ' . QS_REPEAT_MAX_DEPTH . ' repeats.'];
        }
        $aliases[$alias] = array_key_exists('key', $repeat);
    }
    if ($aliases !== [] && (isset($node['component']) || $generated)) {
        return ['repeat', 'A repeat cannot contain a component or a generated policy block.'];
    }
    foreach ($node as $field => $value) {
        if (in_array($field, ['children', 'repeat'], true)) {
            continue;
        }
        if ($field === 'params' && is_array($value)) {
            foreach ($value as $name => $attribute) {
                $folded = strtolower((string) $name);
                if ($aliases !== [] && ($folded === 'data-state-list'
                    || ($folded === 'id' && in_array(false, $aliases, true)))) {
                    return [(string) $name, 'This attribute cannot be used in a repeating subtree.'];
                }
                $allowed = $element && !$generated && (in_array($folded, ['title', 'alt', 'aria-label'], true)
                    || ($folded === 'href' && $tag === 'a') || ($folded === 'src' && $tag === 'img'));
                $error = qs_repeat_token_error($name, $aliases, false)
                    ?? qs_repeat_token_error($attribute, $aliases, $allowed);
                if ($error === null && !$drawing && in_array($folded, ['href', 'src'], true) && is_string($attribute)
                    && str_contains($attribute, '{{row:') && !qs_repeat_address_template($attribute)) {
                    $error = 'An address takes a row value as the whole address, or in a path that starts with /,'
                        . ' as a whole part between slashes or as the whole value of a query name.';
                }
                if ($error !== null) {
                    return [(string) $name, $error];
                }
            }
        } else {
            $raw = $field === 'textKey' && is_string($value) && str_starts_with($value, '__RAW__');
            $error = qs_repeat_token_error($field, $aliases, false)
                ?? qs_repeat_token_error($value, $aliases, $raw);
            if ($error !== null) {
                return [(string) $field, $error];
            }
        }
    }
    return null;
}

/** Find unresolved declarations without contacting a source. */
function qs_repeat_source_warnings(array $structure, string $route): array
{
    require_once __DIR__ . '/resolverRegistry.php';
    $exposed = [];
    foreach (qs_resolvers_for_route($route) as $resolver) {
        if (is_array($resolver['expose'] ?? null)) {
            $exposed += $resolver['expose'];
        }
    }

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
                if (($reference[0] ?? null) === 'resolved' && !array_key_exists($reference[1], $exposed)) {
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
