<?php
/**
 * policyPageHelpers.php — what the two generated policy pages (the cookie page, the privacy page) share: route
 * validation, cascade-create, routes.php persistence, schema regen, leaf page writing, and the blocks a generator
 * owns on a page (marked by POLICY_BLOCK_KEY, merged into a page that exists, the whole page only when asked).
 */

if (!defined('SECURE_FOLDER_PATH')) {
    die('Direct access not allowed');
}

require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/routeHelpers.php';

/**
 * Validate + normalise a policy-page route.
 * @return array{route:string, segments:array, error:?array} error = {code,message}
 */
function policyValidateRoute(string $route): array {
    $route = trim(str_replace('\\', '/', $route), '/');
    $segments = array_values(array_filter(explode('/', $route), fn($s) => $s !== ''));
    if (count($segments) < 1 || count($segments) > 5) {
        return ['route' => $route, 'segments' => [], 'error' => ['code' => 'route.invalid', 'message' => 'Route must have between 1 and 5 segments']];
    }
    foreach ($segments as $seg) {
        if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/D', $seg)) {
            return ['route' => $route, 'segments' => [], 'error' => ['code' => 'route.invalid_segment', 'message' => "Invalid route segment '$seg'. Use lowercase letters, numbers and hyphens (no path parameters)."]];
        }
    }
    return ['route' => $route, 'segments' => $segments, 'error' => null];
}

/** Whether a route chain exists in a ROUTES-shaped array. */
function policyRouteExists(array $segments, array $routes): bool {
    $cur = $routes;
    foreach ($segments as $s) {
        if (!is_array($cur) || !isset($cur[$s])) return false;
        $cur = $cur[$s];
    }
    return true;
}

/** Add a route chain to a ROUTES-shaped array (returns the new array). */
function policyAddRoute(array $segments, array $routes): array {
    $result = $routes;
    $cur = &$result;
    foreach ($segments as $s) {
        if (!isset($cur[$s]) || !is_array($cur[$s])) $cur[$s] = [];
        $cur = &$cur[$s];
    }
    return $result;
}

/**
 * Write a new page (php bootstrap + its structure, empty as every new page starts:
 * generate_page_json()) for an ancestor route.
 * Each file passes the size check first (qs_small_write_guard); false when one is
 * refused — the command answers qs_small_write_refused().
 */
function _policyWriteAncestorPage(array $segments): bool {
    require_once __DIR__ . '/quota.php';
    $name = end($segments);
    $phpPath = PROJECT_PATH . '/templates/pages/' . implode('/', $segments) . '/' . $name . '.php';
    $jsonPath = policyLeafStructurePath($segments);
    $json = generate_page_json($name);
    $php = generate_page_template(implode('/', $segments));
    if ((!file_exists($phpPath) && !qs_small_write_guard($phpPath, strlen($php)))
        || (!file_exists($jsonPath) && !qs_small_write_guard($jsonPath, strlen($json)))) {
        return false;
    }
    foreach ([dirname($phpPath), dirname($jsonPath)] as $d) {
        if (!is_dir($d)) @mkdir($d, 0755, true);
    }
    if (!file_exists($phpPath)) file_put_contents($phpPath, $php, LOCK_EX);
    if (!file_exists($jsonPath)) file_put_contents($jsonPath, $json, LOCK_EX);
    return true;
}

/**
 * Cascade-create any missing route in the chain (writing default ancestor pages),
 * then persist routes.php + regen the client route schema. No-op for an existing
 * leaf. Safe to call after a route-exists check. False when the size check
 * refused a file (qs_small_write_guard): what it wrote is taken back.
 */
function policyCreateRoute(array $segments): bool {
    require_once __DIR__ . '/quota.php';
    $routes = defined('ROUTES') && is_array(ROUTES) ? ROUTES : [];
    $newRoutes = $routes;
    $changed = false;
    for ($i = 1; $i <= count($segments); $i++) {
        $chain = array_slice($segments, 0, $i);
        if (!policyRouteExists($chain, $newRoutes)) {
            $newRoutes = policyAddRoute($chain, $newRoutes);
            $changed = true;
            if ($i < count($segments) && !_policyWriteAncestorPage($chain)) {
                return false;
            }
        }
    }
    if ($changed && defined('ROUTES_PATH')) {
        $content = '<?php return ' . varExportNested($newRoutes) . '; ?>';
        if (!qs_small_write_guard(ROUTES_PATH, strlen($content))) {
            return false;
        }
        if (!qs_write_php_file_atomically(ROUTES_PATH, $content)) {
            return false;
        }
        require_once SECURE_FOLDER_PATH . '/src/functions/projectPublicArtifacts.php';
        // A later refusal puts routes.php back; the schema derived from it with it.
        foreach (qs_public_artifact_targets('scripts/qs-route-schema.js') as $schema) {
            qs_small_write_keep($schema);
        }
        qs_emit_route_schema($newRoutes);
    }
    return true;
}
/** Remove a route chain from a ROUTES-shaped array (returns the new array). */
function policyRemoveRoute(array $segments, array $routes): array {
    if (count($segments) === 1) {
        unset($routes[$segments[0]]);
        return $routes;
    }
    $head = array_shift($segments);
    if (isset($routes[$head]) && is_array($routes[$head])) {
        $routes[$head] = policyRemoveRoute($segments, $routes[$head]);
    }
    return $routes;
}

/**
 * Delete a leaf route: remove it from ROUTES, persist routes.php + regen schema,
 * delete the leaf page files, and prune now-empty folders. Parent routes stay.
 * False when routes.php could not be written, or when the size check refused (it never does: a
 * deletion only shrinks): the page files are then still there.
 */
function policyDeleteRoute(array $segments): bool {
    require_once __DIR__ . '/quota.php';
    $routes = defined('ROUTES') && is_array(ROUTES) ? ROUTES : [];
    $newRoutes = policyRemoveRoute($segments, $routes);
    $name = end($segments);
    $jsonDir = PROJECT_PATH . '/templates/model/json/pages/' . implode('/', $segments);
    $phpDir  = PROJECT_PATH . '/templates/pages/' . implode('/', $segments);
    $content = '<?php return ' . varExportNested($newRoutes) . '; ?>';
    // Guarded like every write of a chain, so a refusal later in the command can
    // put the route and its page files back (qs_small_write_guard).
    if ((defined('ROUTES_PATH') && !qs_small_write_guard(ROUTES_PATH, strlen($content)))
        || !qs_small_write_guard($jsonDir . '/' . $name . '.json', null)
        || !qs_small_write_guard($phpDir . '/' . $name . '.php', null)) {
        return false;
    }
    if (defined('ROUTES_PATH') && !qs_write_php_file_atomically(ROUTES_PATH, $content)) {
        return false;
    }
    require_once SECURE_FOLDER_PATH . '/src/functions/projectPublicArtifacts.php';
    foreach (qs_public_artifact_targets('scripts/qs-route-schema.js') as $schema) {
        qs_small_write_keep($schema);
    }
    qs_emit_route_schema($newRoutes);
    @unlink($jsonDir . '/' . $name . '.json');
    @unlink($phpDir . '/' . $name . '.php');
    @rmdir($jsonDir);
    @rmdir($phpDir);
    return true;
}

/**
 * Write the leaf page: a php bootstrap (only if absent — preserves an existing
 * one) + the json structure (always overwritten with the freshly generated tree).
 * @return bool whether the json structure was written.
 */
function policyWriteLeaf(array $segments, array $structure): bool {
    require_once __DIR__ . '/quota.php';
    $name = end($segments);
    $phpPath = PROJECT_PATH . '/templates/pages/' . implode('/', $segments) . '/' . $name . '.php';
    $jsonPath = policyLeafStructurePath($segments);
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $php = generate_page_template(implode('/', $segments));
    // The size check (qs_small_write_guard): false when refused, and the command
    // answers qs_small_write_refused().
    if ((!file_exists($phpPath) && !qs_small_write_guard($phpPath, strlen($php)))
        || !qs_small_write_guard($jsonPath, qs_json_size($structure, $flags, "\n"))) {
        return false;
    }
    foreach ([dirname($phpPath), dirname($jsonPath)] as $d) {
        if (!is_dir($d)) @mkdir($d, 0755, true);
    }
    if (!file_exists($phpPath)) {
        file_put_contents($phpPath, $php, LOCK_EX);
    }
    return qs_json_write($jsonPath, $structure, $flags, LOCK_EX, "\n");
}

// ── A generator's blocks ───────────────────────────────────────────────────────────────────────────────────
//
// A policy generator owns the blocks it writes and nothing else of a page. A block is ONE node, and it is marked:
// it carries, beside `tag`, `params` and `children`, the key POLICY_BLOCK_KEY valued "<generator>.<block id>"
// (cookiePolicy.table). Nothing draws that key (the renderer and a build read a node's tag, params, children,
// textKey, component and data, and no other key), so it never reaches a page; the structure writers keep it
// (editNode, moveNode, editStructure), and duplicateNode copies it, which is why a second node with the same mark
// is read as the author's copy. The mark says who wrote a node: it is not computed from anything, so it cannot go
// stale as a fact about the node's content could.

/** The node-level key that marks a generator's block. */
const POLICY_BLOCK_KEY = 'generatedBy';

/** The two generators' names: the first part of their blocks' marks. */
const COOKIE_POLICY_GENERATOR = 'cookiePolicy';
const PRIVACY_POLICY_GENERATOR = 'privacyPolicy';

/**
 * What the generators wrote on the site, for a read of the site's sources that leaves it out (qs_site_sources()'s
 * `without`): each generated page's blocks, on the route it was generated at. A link a generator writes itself (a
 * provider's privacy policy, an authority's site) is never a source a page is written from, so a page generated
 * twice says the same thing.
 *
 * @return list<array{struct: string, generator: string}>
 */
function policyGeneratedBlocks(?string $cookieRoute, ?string $privacyRoute): array {
    $out = [];
    foreach ([COOKIE_POLICY_GENERATOR => $cookieRoute, PRIVACY_POLICY_GENERATOR => $privacyRoute] as $generator => $route) {
        $route = is_string($route) ? trim($route, '/') : '';
        if ($route !== '') {
            $out[] = ['struct' => 'page-' . $route, 'generator' => $generator];
        }
    }
    return $out;
}

/** A block's node, marked for its generator ("cookiePolicy", "privacyPolicy") under its id. */
function policyBlock(string $generator, string $id, array $node): array {
    $marked = ['tag' => $node['tag'] ?? 'div', POLICY_BLOCK_KEY => $generator . '.' . $id];
    return $marked + $node;
}

/** Whether a stored structure is one node (the renderer's own test) rather than a list of nodes. */
function policyIsSingleNode(array $structure): bool {
    return isset($structure['tag']) || isset($structure['component']) || isset($structure['textKey']);
}

/** A node's class names. */
function policyNodeClasses(array $node): array {
    $class = $node['params']['class'] ?? null;
    return is_string($class) ? preg_split('/\s+/', trim($class), -1, PREG_SPLIT_NO_EMPTY) : [];
}

/** Whether a structure holds at least one block of this generator, at any depth. */
function policyHoldsBlocks(array $structure, string $generator): bool {
    $prefix = $generator . '.';
    $found = false;
    $walk = static function (array $nodes) use (&$walk, &$found, $prefix): void {
        foreach ($nodes as $node) {
            if ($found || !is_array($node)) {
                continue;
            }
            $mark = $node[POLICY_BLOCK_KEY] ?? null;
            if (is_string($mark) && strncmp($mark, $prefix, strlen($prefix)) === 0) {
                $found = true;
                return;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $walk($node['children']);
            }
        }
    };
    $walk(policyIsSingleNode($structure) ? [$structure] : $structure);
    return $found;
}

/**
 * Whether a page looks like one an older generation wrote whole: it holds no block of this generator, and a
 * node of it carries the generator's page class or one of its block classes ($classPrefix: `qs-cookie-policy`).
 * Such a page is not migrated: its nodes are the author's, and a generation adds the blocks beside them until
 * the page is rebuilt once.
 */
function policyIsOlderGeneration(array $structure, string $generator, string $classPrefix): bool {
    if ($structure === [] || policyHoldsBlocks($structure, $generator)) {
        return false;
    }
    $found = false;
    $walk = static function (array $nodes) use (&$walk, &$found, $classPrefix): void {
        foreach ($nodes as $node) {
            if ($found || !is_array($node)) {
                continue;
            }
            foreach (policyNodeClasses($node) as $class) {
                if ($class === $classPrefix || strncmp($class, $classPrefix . '-', strlen($classPrefix) + 1) === 0
                    || strncmp($class, $classPrefix . '__', strlen($classPrefix) + 2) === 0) {
                    $found = true;
                    return;
                }
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $walk($node['children']);
            }
        }
    };
    $walk(policyIsSingleNode($structure) ? [$structure] : $structure);
    return $found;
}

/**
 * The generator's own page, whole: one `<main>` holding the blocks it has something to say for, in its order.
 * What a new route, an empty page and a rebuild get.
 *
 * @param array<string, ?array> $blocks block id => its node, or null when the generator has nothing to say for it
 */
function policyFreshPage(string $generator, array $blocks, string $pageClass): array {
    $children = [];
    foreach ($blocks as $id => $node) {
        if ($node !== null) {
            $children[] = policyBlock($generator, (string) $id, $node);
        }
    }
    return [['tag' => 'main', 'params' => ['class' => 'container ' . $pageClass], 'children' => $children]];
}

/**
 * A generation on a page that exists: only the generator's blocks change.
 *   - a block found on the page (anywhere in it) is replaced where it stands, its own `class` kept as the page has
 *     it, so a block the author restyled by a class keeps its look; nothing else of the block is kept;
 *   - a block found that the generator has nothing to say for any more is removed, and so is a block of this
 *     generator under an id it no longer knows, and a node of an older generation named in $retiredClasses;
 *   - a block not found that the generator has something to say for is inserted after the nearest block before
 *     it in the generator's order that is on the page; with none, before the nearest one after it; with no block
 *     on the page at all, at the end of the page's first top-level `<main>` (at the top level when it has none);
 *   - a second node carrying a mark already met is the author's copy: its mark is taken off, the node kept.
 * Everything else on the page stays as it is: the wrapper and its classes (the page class is added to the first
 * top-level `<main>` when missing, never a class removed), and every node of the author's.
 *
 * @param array                 $structure      the page as stored: a list of nodes, or one node
 * @param array<string, ?array> $blocks         every block id of the generator, in its order => its node or null
 * @param string[]              $retiredClasses classes of nodes an older generation wrote that none writes now
 * @return array{structure: array, blocks: array<string, string>} blocks: id => written | replaced | removed | absent
 */
function policyMergeBlocks(array $structure, string $generator, array $blocks, string $pageClass, array $retiredClasses = []): array {
    $nodes = policyIsSingleNode($structure) ? [$structure] : array_values($structure);
    $prefix = $generator . '.';
    $report = [];
    $present = [];

    // 1. What is on the page: each block replaced where it stands, or removed.
    $rewrite = static function (array $list) use (&$rewrite, $prefix, $generator, $blocks, &$report, &$present, $retiredClasses): array {
        $out = [];
        foreach ($list as $node) {
            if (!is_array($node)) {
                $out[] = $node;
                continue;
            }
            $mark = $node[POLICY_BLOCK_KEY] ?? null;
            if (is_string($mark) && strncmp($mark, $prefix, strlen($prefix)) === 0) {
                $id = substr($mark, strlen($prefix));
                if (!array_key_exists($id, $blocks)) {
                    continue;                                   // a block no generation writes any more
                }
                if (!isset($report[$id])) {
                    if ($blocks[$id] === null) {
                        $report[$id] = 'removed';
                        continue;
                    }
                    $block = policyBlock($generator, $id, $blocks[$id]);
                    // The block's own class, as the page has it.
                    if (isset($node['params']) && is_array($node['params']) && array_key_exists('class', $node['params'])) {
                        $block['params'] = ['class' => $node['params']['class']] + ($block['params'] ?? []);
                        $block['params']['class'] = $node['params']['class'];
                    } else {
                        unset($block['params']['class']);
                        if (isset($block['params']) && $block['params'] === []) {
                            unset($block['params']);
                        }
                    }
                    $report[$id] = 'replaced';
                    $present[$id] = true;
                    $out[] = $block;
                    continue;
                }
                unset($node[POLICY_BLOCK_KEY]);                 // a copy: the author's
            } elseif ($retiredClasses !== [] && array_intersect(policyNodeClasses($node), $retiredClasses) !== []) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $rewrite($node['children']);
            }
            $out[] = $node;
        }
        return $out;
    };
    $nodes = $rewrite($nodes);

    // 2. What is missing: each block inserted beside its nearest neighbour in the generator's order.
    $ids = array_map('strval', array_keys($blocks));
    $place = static function (array $list, string $anchor, array $block, bool $after) use (&$place): array {
        $out = [];
        $done = false;
        foreach ($list as $node) {
            $isAnchor = !$done && is_array($node) && ($node[POLICY_BLOCK_KEY] ?? null) === $anchor;
            if ($isAnchor && !$after) {
                $out[] = $block;
                $done = true;
            }
            if (!$done && is_array($node) && isset($node['children']) && is_array($node['children'])) {
                [$node['children'], $done] = $place($node['children'], $anchor, $block, $after);
            }
            $out[] = $node;
            if ($isAnchor && $after) {
                $out[] = $block;
                $done = true;
            }
        }
        return [$out, $done];
    };
    foreach ($ids as $index => $id) {
        if (isset($report[$id])) {
            continue;
        }
        if ($blocks[$id] === null) {
            $report[$id] = 'absent';
            continue;
        }
        $block = policyBlock($generator, $id, $blocks[$id]);
        $done = false;
        for ($i = $index - 1; $i >= 0 && !$done; $i--) {
            if (isset($present[$ids[$i]])) {
                [$nodes, $done] = $place($nodes, $prefix . $ids[$i], $block, true);
                break;
            }
        }
        for ($i = $index + 1; $i < count($ids) && !$done; $i++) {
            if (isset($present[$ids[$i]])) {
                [$nodes, $done] = $place($nodes, $prefix . $ids[$i], $block, false);
                break;
            }
        }
        if (!$done) {
            $main = null;
            foreach ($nodes as $at => $node) {
                if (is_array($node) && strtolower((string) ($node['tag'] ?? '')) === 'main') {
                    $main = $at;
                    break;
                }
            }
            if ($main !== null) {
                $nodes[$main]['children'] = array_merge(is_array($nodes[$main]['children'] ?? null) ? $nodes[$main]['children'] : [], [$block]);
            } else {
                $nodes[] = $block;
            }
        }
        $report[$id] = 'written';
        $present[$id] = true;
    }

    // 3. The page's class on its first top-level <main>, added when missing.
    foreach ($nodes as $at => $node) {
        if (is_array($node) && strtolower((string) ($node['tag'] ?? '')) === 'main') {
            $classes = policyNodeClasses($node);
            if (!in_array($pageClass, $classes, true)) {
                $classes[] = $pageClass;
                $nodes[$at]['params'] = is_array($node['params'] ?? null) ? $node['params'] : [];
                $nodes[$at]['params']['class'] = implode(' ', $classes);
            }
            break;
        }
    }

    // In the generator's order, whatever happened to each.
    $ordered = [];
    foreach ($ids as $id) {
        $ordered[$id] = $report[$id];
    }
    // A page stored as one node stays one node while it is one: its nodes keep the ids the editor gave them.
    if (policyIsSingleNode($structure) && count($nodes) === 1) {
        $nodes = $nodes[0];
    }
    return ['structure' => $nodes, 'blocks' => $ordered];
}

/**
 * What a generation would write, as one short text: the blocks the generator has something to say for, in its
 * order, as they are built. Recorded with the page at each generation and compared by the status commands, so the
 * panel can say when a page no longer matches the settings it was written from.
 *
 * @param array<string, ?array> $blocks
 */
function policyBlocksFingerprint(array $blocks): string {
    return sha1((string) json_encode($blocks, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * A block's text as a page in $lang would show it, for the panel to quote before anything is written: a raw text
 * as written, a key's word as the site's pages show it (qs_translation_shown_word()), else the word $seed would
 * give it (qs_starting_texts_plan()'s entries), else QuickSite's own word; an element's children in order.
 */
function policyBlockText(array $node, string $lang, array $seed = []): string {
    require_once __DIR__ . '/translationHelpers.php';
    require_once __DIR__ . '/startingTexts.php';
    if (isset($node['textKey']) && is_string($node['textKey'])) {
        $key = $node['textKey'];
        if (strncmp($key, '__RAW__', 7) === 0) {
            return substr($key, 7);
        }
        $word = qs_translation_shown_word($lang, $key);
        if ($word !== null && $word !== '') {
            return $word;
        }
        foreach ($seed as $entry) {
            if (($entry['key'] ?? null) !== $key) {
                continue;
            }
            if (is_string($entry['word'] ?? null)) {
                return (string) qs_starting_word($lang, $entry['word'], is_array($entry['params'] ?? null) ? $entry['params'] : []);
            }
            if (is_array($entry['byLanguage'] ?? null)) {
                return (string) qs_starting_text_in($entry['byLanguage'], $lang);
            }
            return (string) ($entry['text'] ?? '');
        }
        return (string) (qs_starting_word($lang, $key) ?? $key);
    }
    $text = '';
    foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
        $text .= is_array($child) ? policyBlockText($child, $lang, $seed) : '';
    }
    return $text;
}

/** The elements that only hold others: a page left with nothing but these, empty, holds nothing of the author's. */
const POLICY_WRAPPER_TAGS = ['main', 'div', 'section', 'article', 'header', 'footer', 'aside', 'nav'];

/** A structure with every block of this generator taken out, at any depth (a page stored as one node stays one). */
function policyRemoveBlocks(array $structure, string $generator): array {
    $prefix = $generator . '.';
    $strip = static function (array $nodes) use (&$strip, $prefix): array {
        $out = [];
        foreach ($nodes as $node) {
            $mark = is_array($node) ? ($node[POLICY_BLOCK_KEY] ?? null) : null;
            if (is_string($mark) && strncmp($mark, $prefix, strlen($prefix)) === 0) {
                continue;
            }
            if (is_array($node) && isset($node['children']) && is_array($node['children'])) {
                $node['children'] = $strip($node['children']);
            }
            $out[] = $node;
        }
        return $out;
    };
    if (policyIsSingleNode($structure)) {
        $left = $strip([$structure]);
        return $left === [] ? [] : $left[0];
    }
    return $strip(array_values($structure));
}

/**
 * Whether a structure holds anything of the author's: a text, a placed component, or an element other than an empty
 * wrapper (POLICY_WRAPPER_TAGS holding nothing of the author's). What deleting a generated page asks of the page left
 * once its blocks are taken out.
 */
function policyHoldsOwnParts(array $structure): bool {
    foreach (policyIsSingleNode($structure) ? [$structure] : $structure as $node) {
        if (!is_array($node)) {
            continue;
        }
        if (isset($node['component']) || (isset($node['textKey']) && $node['textKey'] !== '')) {
            return true;
        }
        $tag = strtolower((string) ($node['tag'] ?? ''));
        if ($tag !== '' && !in_array($tag, POLICY_WRAPPER_TAGS, true)) {
            return true;
        }
        if (is_array($node['children'] ?? null) && policyHoldsOwnParts($node['children'])) {
            return true;
        }
    }
    return false;
}

/**
 * Whether the page at a route holds anything of the author's beside this generator's blocks; null when the route or
 * its page does not exist. What the panel's Delete question names.
 */
function policyPageOwnParts(array $segments, string $generator): ?bool {
    $routes = defined('ROUTES') && is_array(ROUTES) ? ROUTES : [];
    $current = policyRouteExists($segments, $routes) ? policyReadLeaf($segments) : null;
    return $current === null ? null : policyHoldsOwnParts(policyRemoveBlocks($current, $generator));
}

/**
 * A generated page deleted (deleteCookiePolicy, deletePrivacyPolicy): the generator's blocks taken out. The route and
 * its page go when nothing of the author's is left on it (policyHoldsOwnParts()); otherwise the page stays, written
 * without the blocks, and its route with it. A refusal of the size check is answered here.
 *
 * @return array{routeDeleted: bool, pageKept: bool} both false when the route was already gone
 */
function policyDeleteGenerated(array $segments, string $generator, ?array $noticeSeed = null): array {
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    require_once __DIR__ . '/quota.php';
    $routes = defined('ROUTES') && is_array(ROUTES) ? ROUTES : [];
    if (!policyRouteExists($segments, $routes)) {
        return ['routeDeleted' => false, 'pageKept' => false, 'translationsRemoved' => []];
    }
    $current = policyReadLeaf($segments) ?? [];
    $left = policyRemoveBlocks($current, $generator);
    if (!policyHoldsOwnParts($left)) {
        if (!policyDeleteRoute($segments)) {
            qs_small_write_send_refusal();
            qs_small_write_rollback(qs_small_write_journal());
            ApiResponse::create(500, 'server.operation_failed')
                ->withMessage('Failed to update routes file')
                ->send();
        }
        return ['routeDeleted' => true, 'pageKept' => false,
            'translationsRemoved' => policyPruneTranslations($current, [], $generator, $noticeSeed)];
    }
    if (!policyWriteLeaf($segments, $left)) {
        qs_small_write_send_refusal();
        ApiResponse::create(500, 'server.operation_failed')
            ->withMessage('Failed to write the page at /' . implode('/', $segments))
            ->send();
    }
    return ['routeDeleted' => false, 'pageKept' => true,
        'translationsRemoved' => policyPruneTranslations($current, [], $generator, $noticeSeed)];
}

/** The structure path for a validated route in the current project or a newly copied one. */
function policyLeafStructurePath(array $segments, ?string $projectPath = null): string {
    return ($projectPath ?? PROJECT_PATH) . '/templates/model/json/pages/' . implode('/', $segments) . '/' . end($segments) . '.json';
}

/** The structure a leaf page holds now, or null when it has none (no file, or one that is no structure). */
function policyReadLeaf(array $segments): ?array {
    $jsonPath = policyLeafStructurePath($segments);
    if (!is_file($jsonPath)) {
        return null;
    }
    $structure = json_decode((string) @file_get_contents($jsonPath), true);
    return is_array($structure) ? $structure : null;
}

/**
 * What a generation writes at a route, decided before anything is written.
 *
 * The generator's own page, whole (policyFreshPage()), on a route that does not exist, on an empty page and when
 * $rebuild asks for it; on any other page only its blocks (policyMergeBlocks()). A route that exists needs
 * $overwrite (the author accepted that its page changes) when the page holds none of the generator's blocks yet or
 * when it is rebuilt; a page that holds them is generated again with no confirmation.
 *
 * @param string                $label    what the page is, for the refusal's message ("cookie-policy")
 * @param array<string, ?array> $blocks   every block id of the generator, in its order => its node or null
 * @return array{refused: ?array, exists: bool, structure: array, blocks: array<string, string>, rebuilt: bool,
 *               olderPage: bool} refused: the 409 to answer (code, message, data), null when the page is written;
 *               olderPage: the page looks written whole by an older generation (its unmarked parts stay until it is
 *               rebuilt once)
 */
function policyPlanGeneration(array $segments, string $label, string $generator, array $blocks, string $pageClass,
    array $retiredClasses, bool $overwrite, bool $rebuild): array {
    $routes = defined('ROUTES') && is_array(ROUTES) ? ROUTES : [];
    $exists = policyRouteExists($segments, $routes);
    $current = $exists ? (policyReadLeaf($segments) ?? []) : [];
    $holds = $current !== [] && policyHoldsBlocks($current, $generator);
    $route = implode('/', $segments);
    $plan = ['refused' => null, 'exists' => $exists, 'structure' => [], 'blocks' => [], 'rebuilt' => false,
        'olderPage' => $exists && !$rebuild && policyIsOlderGeneration($current, $generator, preg_replace('/-page$/', '', $pageClass))];
    if (!$exists) {
        require_once __DIR__ . '/aliasPolicy.php';
        $hidden = qs_alias_in_the_way($segments, $routes);
        if ($hidden !== null) {
            $plan['refused'] = ['code' => 'api.error.conflict', 'message' => $hidden['message'], 'data' => ['route' => '/' . $route, 'alias' => $hidden['alias']]];
            return $plan;
        }
    }
    if ($exists && !$overwrite && ($rebuild || !$holds)) {
        $plan['refused'] = [
            'code'    => 'route.exists',
            'message' => $rebuild
                ? "Route /$route already exists — its whole page would be replaced with the $label page."
                : "Route /$route already exists — the $label's blocks would be added to this page.",
            'data'    => ['route' => '/' . $route, 'exists' => true, 'needsConfirm' => true, 'rebuild' => $rebuild],
        ];
        return $plan;
    }
    if (!$exists || $current === [] || $rebuild) {
        $plan['structure'] = policyFreshPage($generator, $blocks, $pageClass);
        foreach ($blocks as $id => $node) {
            $plan['blocks'][(string) $id] = $node === null ? 'absent' : 'written';
        }
        $plan['rebuilt'] = $exists && $current !== [] && $rebuild;
        return $plan;
    }
    $merged = policyMergeBlocks($current, $generator, $blocks, $pageClass, $retiredClasses);
    $plan['structure'] = $merged['structure'];
    $plan['blocks'] = $merged['blocks'];
    return $plan;
}

/**
 * A generation written (a plan of policyPlanGeneration() it did not refuse): the route made when it did not exist,
 * the page written, then the words the blocks show seeded where the site has none (qs_starting_keys_seed()): the
 * keys the blocks name, the page's title (`page.titles.<route>`) from $titleWord, and $seed, the words a value of
 * the page makes (a duration, a count, a name), which come first. Never a whole tree of words the page does not
 * show. A refusal of the size check is answered here.
 *
 * @param array<string, ?array> $blocks the generator's blocks, as built
 * @return array{languagesSeeded: array<string, int>, languagesFailed: string[]}
 */
function policyWriteGeneration(array $segments, array $plan, array $blocks, string $generator, string $titleWord,
    array $seed, ?array $noticeSeed = null): array {
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    require_once __DIR__ . '/quota.php';
    require_once __DIR__ . '/translationHelpers.php';
    require_once __DIR__ . '/startingTexts.php';
    $current = $plan['exists'] ? (policyReadLeaf($segments) ?? []) : [];
    if (!$plan['exists'] && !policyCreateRoute($segments)) {
        qs_small_write_send_refusal();
        qs_small_write_rollback(qs_small_write_journal());
        ApiResponse::create(500, 'server.operation_failed')
            ->withMessage('Failed to create the route at /' . implode('/', $segments))
            ->send();
    }
    if (!policyWriteLeaf($segments, $plan['structure'])) {
        qs_small_write_send_refusal();
        qs_small_write_rollback(qs_small_write_journal());
        ApiResponse::create(500, 'server.operation_failed')
            ->withMessage('Failed to write the page structure at /' . implode('/', $segments))
            ->send();
    }
    $keys = qs_node_translation_keys(array_values(array_filter($blocks)), PROJECT_PATH, false);
    $seeded = qs_starting_keys_seed($keys, array_merge(
        [['key' => 'page.titles.' . implode('/', $segments), 'word' => $titleWord]], $seed));
    return $seeded + ['translationsRemoved' => policyPruneTranslations($current, $keys, $generator, $noticeSeed)];
}


/** Remove old starting texts only where the site no longer has a reference to their keys. */
function policyPruneTranslations(array $current, array $newKeys, string $generator, ?array $noticeSeed = null): array {
    require_once __DIR__ . '/translationHelpers.php';
    require_once __DIR__ . '/startingTexts.php';
    require_once __DIR__ . '/quota.php';
    $blocks = [];
    $prefix = $generator . '.';
    $walk = static function (array $nodes) use (&$walk, &$blocks, $prefix): void {
        foreach ($nodes as $node) {
            if (!is_array($node)) continue;
            $mark = $node[POLICY_BLOCK_KEY] ?? null;
            if (is_string($mark) && str_starts_with($mark, $prefix)) {
                $blocks[$mark] ??= $node;
            } elseif (is_array($node['children'] ?? null)) {
                $walk($node['children']);
            }
        }
    };
    $walk(policyIsSingleNode($current) ? [$current] : $current);
    $candidates = array_diff(qs_node_translation_keys(array_values($blocks), PROJECT_PATH, false), $newKeys);
    if ($candidates === []) return [];

    // A source that cannot be read could still use any candidate.
    try {
        $sites = qs_site_translation_keys(PROJECT_PATH, $complete);
    } catch (Throwable $e) {
        return [];
    }
    if (!$complete) return [];

    $entries = [];
    foreach (array_diff($candidates, array_keys(qs_site_translation_keys_named($sites))) as $key) {
        $entry = null;
        if ($generator === COOKIE_POLICY_GENERATOR) {
            if (str_starts_with($key, 'consent.policy.') || str_starts_with($key, 'consent.category.')) {
                $entry = ['key' => $key, 'word' => $key];
            }
            if (str_starts_with($key, 'consent.policy.retention_') && qs_starting_word('en', $key) === null) {
                $entry = consentDurationSeedEntry($key, substr($key, strlen('consent.policy.retention_')));
            }
        } elseif ($generator === PRIVACY_POLICY_GENERATOR) {
            require_once __DIR__ . '/privacyPageHelpers.php';
            $entry = privacyPolicyPruneSeed($key, $noticeSeed);
            if ($entry === null && str_starts_with($key, 'privacy.policy.')) {
                $entry = ['key' => $key, 'word' => $key];
            }
        }
        if ($entry !== null) $entries[$key] = $entry;
    }
    if ($entries === []) return [];

    $targets = [];
    foreach (qs_project_language_codes() as $lang) {
        if (!RegexPatterns::match('language_code', $lang)) continue;
        $targets[$lang] = $lang;
        if (qs_translation_copies_to_default($lang)) $targets['default'] = qs_project_default_language();
    }
    $removed = [];
    foreach ($targets as $name => $lang) {
        $file = PROJECT_PATH . '/translate/' . $name . '.json';
        $original = is_file($file) ? @file_get_contents($file) : false;
        $tree = is_string($original) ? json_decode($original, true) : null;
        if (!is_array($tree)) continue;

        $keys = [];
        foreach ($entries as $key => $entry) {
            $expected = qs_starting_entry_text($entry, $lang);
            if ($expected !== null && $expected !== '' && qs_translation_tree_text($tree, $key) === $expected
                && qs_translation_unset_tree_key($tree, $key)) {
                $keys[] = $key;
            }
        }
        if ($keys !== [] && @file_get_contents($file) === $original
            && qs_small_write_guard($file, qs_json_size($tree, QS_STARTING_TEXTS_JSON_FLAGS))
            && qs_json_write($file, $tree, QS_STARTING_TEXTS_JSON_FLAGS, LOCK_EX)) {
            $removed[$name] = $keys;
        }
        qs_small_write_send_refusal();
    }
    return $removed;
}
