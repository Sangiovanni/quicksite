<?php
/**
 * siteSources.php — where an address leads, and every source of a site.
 *
 * THE ADDRESS RULE. An address is read once into its form (qs_address_form()), and every question the engine
 * asks about where an address leads is asked of that form:
 *   - does it leave the site: qs_address_outside(), for the sources below and, through its twin in the panel
 *     (QSAddress, public/admin/assets/js/core/address.js), for the editor's notice of outside pictures;
 *   - is it one of the site's routes: analyzeReachability's links, the editor's route picker;
 *   - does it leave a template's preview: secure/tools/template-previews.php.
 * The two readers (this one and its twin) answer alike for every address: a change to one is a change to both.
 *
 * THE SOURCES. A source is an address a visitor's browser may ask a server for because of the site: what a page
 * loads (a picture, a video, a frame, a stylesheet, a font) and where its links and forms lead. qs_site_sources()
 * lists each one where a page draws it, as internal or outside, with what kind it is and when it is asked for.
 * It reads the site as it is written and stores nothing: an address is classified whenever it is listed, so an
 * address edited later never leaves a stale answer behind.
 */

// ── The address rule ───────────────────────────────────────────────────────────────────────────────────────

if (!function_exists('qs_address_form')) {
    /**
     * An address read into its form, as written (the caller trims it when it comes from an attribute):
     *   empty     ''
     *   fragment  it starts with `#`
     *   absolute  `http://…`, `https://…` (any letter case) or `//…`: `host` is its server, in lower case, a port
     *             kept as written, a user part and a closing dot left out
     *   scheme    any other scheme (`mailto:`, `tel:`, `data:`, …), and `http:` or `https:` not followed by `//`
     *   root      it starts with one `/`
     *   relative  anything else (`contact`, `./a.png`, `../a.png`, `?page=2`, a placeholder)
     *
     * @return array{form: string, host: ?string}
     */
    function qs_address_form(string $address): array
    {
        if ($address === '') {
            return ['form' => 'empty', 'host' => null];
        }
        if ($address[0] === '#') {
            return ['form' => 'fragment', 'host' => null];
        }
        $rest = null;
        if (strncmp($address, '//', 2) === 0) {
            $rest = substr($address, 2);
        } elseif (preg_match('/^([a-z][a-z0-9+.-]*):/i', $address, $m) === 1) {
            $scheme = strtolower($m[1]);
            $after = substr($address, strlen($m[0]));
            if (($scheme !== 'http' && $scheme !== 'https') || strncmp($after, '//', 2) !== 0) {
                return ['form' => 'scheme', 'host' => null];
            }
            $rest = substr($after, 2);
        }
        if ($rest !== null) {
            $authority = substr($rest, 0, strcspn($rest, '/?#'));
            $at = strrpos($authority, '@');
            if ($at !== false) {
                $authority = substr($authority, $at + 1);
            }
            return ['form' => 'absolute', 'host' => rtrim(strtolower($authority), '.')];
        }
        return ['form' => $address[0] === '/' ? 'root' : 'relative', 'host' => null];
    }
}

if (!function_exists('qs_address_outside')) {
    /**
     * THE rule: an address leaves the site when it is absolute and its server is not one of the site's own.
     * A relative address, a root one, a fragment and a scheme with no server never do.
     *
     * @param string[] $siteHosts the servers that are the site itself, in lower case
     */
    function qs_address_outside(string $address, array $siteHosts = []): bool
    {
        $form = qs_address_form($address);
        return $form['form'] === 'absolute' && !in_array($form['host'], $siteHosts, true);
    }
}

if (!function_exists('qs_address_trim')) {
    /**
     * An attribute's address as a browser reads it: what its address reader leaves out at both ends, every
     * character up to the space (the control characters and the space; a no-break space stays, as it does there).
     */
    function qs_address_trim(string $address): string
    {
        return trim($address, "\x00..\x20");
    }
}

// ── The sources ────────────────────────────────────────────────────────────────────────────────────────────

/** The kinds a source has: what a build's confirmation counts by. */
const QS_SOURCE_KINDS = ['picture', 'media', 'frame', 'script', 'style', 'font', 'link'];
/** When a source is asked for: as the page loads, when a video or a sound is played, on a click, or by another
 *  site when a link to the page is shared (the link-preview picture). */
const QS_SOURCE_LOADS = ['load', 'play', 'click', 'share'];
/** Where an internal source comes from: Media, one of the site's pages, QuickSite's own files, anything else. */
const QS_SOURCE_ORIGINS = ['media', 'page', 'engine', 'other'];
/** How many component calls deep a placement is followed, and never into itself (the renderer's own limit). */
const QS_SOURCES_COMPONENT_DEPTH = 10;

/** What the walk reads beside this file. */
function qs_site_sources_require(): void
{
    require_once __DIR__ . '/utilsManagement.php';      // scanAllPageJsonFiles, loadJsonStructure, flattenRoutes
    require_once __DIR__ . '/translationHelpers.php';   // qs_site_keys_fill: a component's data written into it
    require_once __DIR__ . '/componentPolicy.php';
    require_once __DIR__ . '/projectLanguage.php';
    require_once __DIR__ . '/apiRegistry.php';
    require_once __DIR__ . '/resolverRegistry.php';
    require_once __DIR__ . '/runtimeHandoff.php';       // qs_page_icon_path, qs_page_icon_linked
    require_once __DIR__ . '/socialPreview.php';
    require_once __DIR__ . '/../classes/UrlPolicy.php';
    require_once __DIR__ . '/../classes/CssParser.php';
    require_once __DIR__ . '/runtimePlaceholders.php';  // qs_attribute_word_keys, QS_WORD_PLACEHOLDER
    require_once __DIR__ . '/policyPageHelpers.php';    // POLICY_BLOCK_KEY: a generator's block, left out on request
}

/**
 * Every source of the bound project's site.
 *
 * Read where a page draws it: each page's structure, the menu, the footer and the consent layer's two parts, a
 * placed component followed as the renderer draws it (its enums chosen, its data written into it, the call's
 * params over its root's), so an address a page hands a component is the address listed; then the stylesheet
 * (each `url()` and `@import`), and the head (the stylesheet's link, the icon, each link-preview picture). A
 * component placed nowhere is no source of the site; `struct` reads one structure alone, a component's file as
 * it stands among them.
 *
 * Each source:
 *   struct, node      where it is drawn, as the editor's selection reads it: `page-<route>`, `menu`, `footer`,
 *                     `consent-banner`, `consent-popup`, `component-<name>` and the node's id; `stylesheet` and
 *                     `head` have no node (null)
 *   component, componentNode  when a placed component draws it: its name and the node that places it
 *   element, attribute  the tag and the attribute holding the address; a stylesheet's source has `selector`,
 *                     `property`, `media` and `atRule` instead (an inline style: `attribute` style and `property`)
 *   address, host     as written; the server's name, null when the address names none
 *   outside           true, false, or null when a value written later decides: the address starts with a run-time
 *                     value, or with a slot of a component read in its own file
 *   origin            of an internal source: one of QS_SOURCE_ORIGINS; null otherwise
 *   kind, loads       one of QS_SOURCE_KINDS, one of QS_SOURCE_LOADS
 *   dynamic, apiHost  an address a run-time value fills ({{param:…}}, {{resolved:…}}, a bound attribute); the
 *                     server of the API whose answer fills it, when a resolver of the page's route names it
 *   page              a link-preview picture's route, null for the site's own
 *   player            on a video or a sound (kind `media`): the element that plays it, `video` or `audio` (a
 *                     `<source>` or a `<track>` says it through its parent)
 *   newTab            on a link a click follows from an `<a>` or an `<area>`: whether it opens another tab or
 *                     window (a `target` other than `_self`, `_parent` and `_top`)
 *   word, languages   on an address naming a word of the site (`{{word:KEY}}`, filled in the page's language): the
 *                     key, and the languages whose word gives this address; the address is listed as each language
 *                     draws it, once per distinct address, and as written (`outside` null) when no language has
 *                     the word
 *
 * `without` leaves out what a generator wrote on one page: the nodes inside its blocks (policyMergeBlocks()), so a
 * page written from the site's sources never reads its own links back.
 *
 * Not sources: an empty address, a fragment, and an address whose scheme names no server (`mailto:`, `tel:`,
 * `data:`): nothing is asked of a server for them. A `<link>` a browser never fetches (`canonical`, `alternate`)
 * and a `cite` are left out the same way; a `<base>` is not followed.
 *
 * @param array{struct?: ?string, siteHosts?: string[], declared?: array<string, string>, projectPath?: string,
 *              contentPath?: ?string, without?: ?array} $options `declared`: server name => how the site declares
 *              it, for `hosts`; `without`: ['struct' => 'page-<route>', 'generator' => 'privacyPolicy'], or a list
 *              of them
 * @return array{sources: list<array>, hosts: list<array>, counts: array, siteHosts: string[], structs: string[]}
 */
function qs_site_sources(array $options = []): array
{
    qs_site_sources_require();
    $projectPath = rtrim(str_replace('\\', '/', (string) ($options['projectPath'] ?? PROJECT_PATH)), '/');
    $contentPath = $options['contentPath'] ?? (defined('PUBLIC_CONTENT_PATH') ? PUBLIC_CONTENT_PATH : null);
    $only = isset($options['struct']) && is_string($options['struct']) && $options['struct'] !== '' ? $options['struct'] : null;
    $siteHosts = [];
    foreach (is_array($options['siteHosts'] ?? null) ? $options['siteHosts'] : [] as $host) {
        if (is_string($host) && $host !== '') {
            $siteHosts[] = strtolower($host);
        }
    }
    $json = $projectPath . '/templates/model/json';

    $routesFile = $projectPath . '/routes.php';
    $routes = is_file($routesFile) ? (static function (string $f) { return include $f; })($routesFile) : [];
    $ctx = [
        'componentsDir' => $json . '/components',
        'siteHosts'     => $siteHosts,
        'routes'        => is_array($routes) ? flattenRoutes($routes) : [],
        'languages'     => array_values(array_filter(qs_project_language_codes(), 'is_string')),
        'apis'          => qs_api_load_config($projectPath)['apis'],
        'resolvers'     => qs_resolvers_load_sidecar($projectPath),
        'without'       => qs_sources_without($options['without'] ?? null),
    ];

    // The structures, in the order the answer lists them: each page by its route, the two layout structures,
    // the consent layer once generated.
    $structures = [];
    $pages = scanAllPageJsonFiles($projectPath);
    usort($pages, static fn(array $a, array $b): int => strcmp((string) $a['route'], (string) $b['route']));
    foreach ($pages as $page) {
        $structures['page-' . $page['route']] = ['file' => $page['path'], 'route' => (string) $page['route']];
    }
    foreach (['menu', 'footer', 'consent-banner', 'consent-popup'] as $layout) {
        if (is_file("$json/$layout.json")) {
            $structures[$layout] = ['file' => "$json/$layout.json", 'route' => null];
        }
    }

    $sources = [];
    $structs = array_merge(array_keys($structures), ['stylesheet', 'head']);
    if ($only !== null && strncmp($only, 'component-', 10) === 0) {
        // One component alone, as its file stands: what the editor shows when it edits the component.
        $path = qs_resolve_component_path(substr($only, 10), $ctx['componentsDir']);
        $template = $path !== null ? loadJsonStructure($path) : null;
        if (is_array($template)) {
            unset($template['__enums__']);
            qs_sources_of_structure($template, ['struct' => $only, 'route' => null], $ctx, $sources, [substr($only, 10)]);
        }
    } else {
        foreach ($structures as $struct => $info) {
            if ($only !== null && $only !== $struct) {
                continue;
            }
            $structure = loadJsonStructure($info['file']);
            if (is_array($structure)) {
                qs_sources_of_structure($structure, ['struct' => $struct, 'route' => $info['route']], $ctx, $sources, []);
            }
        }
        if (($only === null || $only === 'stylesheet') && $contentPath !== null) {
            $css = @file_get_contents($contentPath . '/style/style.css');
            if (is_string($css) && $css !== '') {
                qs_sources_of_stylesheet($css, $ctx, $sources);
            }
        }
        if ($only === null || $only === 'head') {
            qs_sources_of_head($projectPath, $contentPath, $ctx, $sources);
        }
    }

    return [
        'sources'   => $sources,
        'hosts'     => qs_sources_hosts($sources, is_array($options['declared'] ?? null) ? $options['declared'] : []),
        'counts'    => qs_sources_counts($sources),
        'siteHosts' => $siteHosts,
        'structs'   => $structs,
    ];
}

/**
 * The `without` option read: structure => the mark prefixes of the generators whose blocks are left out there
 * ("privacyPolicy."). Anything not shaped as the option says is ignored.
 *
 * @return array<string, list<string>>
 */
function qs_sources_without($option): array
{
    $list = is_array($option) && isset($option['struct']) ? [$option] : (is_array($option) ? $option : []);
    $out = [];
    foreach ($list as $one) {
        if (is_array($one) && is_string($one['struct'] ?? null) && is_string($one['generator'] ?? null) && $one['generator'] !== '') {
            $out[$one['struct']][] = $one['generator'] . '.';
        }
    }
    return $out;
}

/** A structure's sources: one node (its root's id is empty, as the renderer numbers it) or a list of nodes. */
function qs_sources_of_structure(array $structure, array $place, array $ctx, array &$out, array $stack): void
{
    if (isset($structure['tag']) || isset($structure['component']) || isset($structure['textKey'])) {
        qs_sources_walk($structure, [], $place, $ctx, $out, $stack, null);
        return;
    }
    foreach (array_values($structure) as $index => $node) {
        qs_sources_walk($node, [$index], $place, $ctx, $out, $stack, null);
    }
}

/**
 * One node and its children, numbered as the renderer numbers them: a child's id is its parent's and its place
 * among the children; a placed component's root takes the id of the node that places it.
 *
 * @param int[]      $path   the node's id, as a list
 * @param string[]   $stack  the components the walk is inside of
 * @param array|null $parent the element holding this node (a `<source>` reads its `<video>`'s preload)
 */
function qs_sources_walk($node, array $path, array $place, array $ctx, array &$out, array $stack, ?array $parent): void
{
    if (!is_array($node) || isset($node['textKey'])) {
        return;
    }
    // A block a generator wrote on this structure, when the caller leaves that generator's blocks out.
    $mark = $node[POLICY_BLOCK_KEY] ?? null;
    if (is_string($mark) && !isset($place['component'])) {
        foreach ($ctx['without'][$place['struct']] ?? [] as $prefix) {
            if (strncmp($mark, $prefix, strlen($prefix)) === 0) {
                return;
            }
        }
    }
    if (isset($node['component'])) {
        $name = $node['component'];
        if (!is_string($name) || in_array($name, $stack, true) || count($stack) >= QS_SOURCES_COMPONENT_DEPTH) {
            return;
        }
        $file = qs_resolve_component_path($name, $ctx['componentsDir']);
        $template = $file !== null ? loadJsonStructure($file) : null;
        if (!is_array($template)) {
            return;
        }
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $enums = is_array($template['__enums__'] ?? null) ? $template['__enums__'] : [];
        unset($template['__enums__']);
        $template = qs_bind_component_template($template, qs_component_enum_data($enums, $data));
        $template = qs_component_call_params($template, $node['params'] ?? null);
        if (!is_array($template) || !(isset($template['tag']) || isset($template['component']))) {
            return;
        }
        $place['component'] = $name;
        $place['componentNode'] = implode('.', $path);
        $stack[] = $name;
        qs_sources_walk($template, $path, $place, $ctx, $out, $stack, $parent);
        return;
    }
    if (!isset($node['tag']) || !is_string($node['tag'])) {
        return;
    }
    qs_sources_of_node($node, $path, $place, $ctx, $parent, $out);
    if (isset($node['children']) && is_array($node['children'])) {
        foreach (array_values($node['children']) as $index => $child) {
            qs_sources_walk($child, array_merge($path, [$index]), $place, $ctx, $out, $stack, $node);
        }
    }
}

/** An element's params by lower-case name: an attribute's name counts in any letter case. */
function qs_sources_params(?array $node): array
{
    $params = [];
    foreach (is_array($node['params'] ?? null) ? $node['params'] : [] as $name => $value) {
        if (is_string($name)) {
            $params[strtolower($name)] = $value;
        }
    }
    return $params;
}

/** The sources one element's attributes name. */
function qs_sources_of_node(array $node, array $path, array $place, array $ctx, ?array $parent, array &$out): void
{
    $tag = strtolower($node['tag']);
    $params = qs_sources_params($node);
    $parentTag = is_array($parent) && is_string($parent['tag'] ?? null) ? strtolower($parent['tag']) : null;
    $where = [
        'struct'        => $place['struct'],
        'node'          => implode('.', $path),
        'component'     => $place['component'] ?? null,
        'componentNode' => $place['componentNode'] ?? null,
        'element'       => $tag,
    ];

    foreach ($params as $name => $value) {
        if (!is_string($value) || $value === '') {
            continue;
        }
        if ($name === 'style') {
            // An inline style's url(): asked for as the page loads, a picture unless a font's own rule.
            foreach (CssParser::declarationAddresses($value) as $found) {
                qs_sources_add($out, $where + ['attribute' => 'style', 'property' => $found['property']],
                    $found['address'], ['kind' => 'picture', 'loads' => 'load'], $ctx, $place['route'] ?? null);
            }
            continue;
        }
        if ($tag === 'meta' && $name === 'content') {
            // A refresh's address: the page leads there by itself.
            $at = UrlPolicy::isRefresh((string) ($params['http-equiv'] ?? '')) ? UrlPolicy::refreshAddress($value) : null;
            if ($at !== null) {
                qs_sources_add($out, $where + ['attribute' => 'content'], substr($value, $at[0], $at[1]),
                    ['kind' => 'link', 'loads' => 'load'], $ctx, $place['route'] ?? null);
            }
            continue;
        }
        if (!UrlPolicy::isUrlAttribute($name)) {
            continue;
        }
        $kind = qs_source_kind($tag, $name, $params, $parentTag, qs_sources_params($parent));
        if ($kind === null) {
            continue;
        }
        $kind += qs_source_extras($tag, $params, $parentTag, $kind);
        if (UrlPolicy::isSrcsetAttribute($name)) {
            foreach (UrlPolicy::srcsetAddresses($value) as [$at, $length]) {
                qs_sources_add($out, $where + ['attribute' => $name], substr($value, $at, $length), $kind, $ctx, $place['route'] ?? null);
            }
        } elseif ($name === 'ping') {
            foreach (preg_split('/[ \t\n\f\r]+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $address) {
                qs_sources_add($out, $where + ['attribute' => $name], $address, $kind, $ctx, $place['route'] ?? null);
            }
        } else {
            qs_sources_add($out, $where + ['attribute' => $name], $value, $kind, $ctx, $place['route'] ?? null);
        }
    }

    // An attribute a list's data fills at run time (data-bind with data-bind-attr): its address is known only
    // in the visitor's browser.
    $bound = is_string($params['data-bind-attr'] ?? null) ? strtolower(trim($params['data-bind-attr'])) : '';
    if ($bound !== '' && is_string($params['data-bind'] ?? null) && $params['data-bind'] !== '' && UrlPolicy::isUrlAttribute($bound)) {
        $kind = qs_source_kind($tag, $bound, $params, $parentTag, qs_sources_params($parent));
        if ($kind !== null) {
            $out[] = $where + [
                'attribute' => $bound, 'address' => null, 'host' => null, 'outside' => null, 'origin' => null,
                'kind' => $kind['kind'], 'loads' => $kind['loads'], 'dynamic' => true, 'apiHost' => null,
                'bound' => $params['data-bind'],
            ] + qs_source_extras($tag, $params, $parentTag, $kind);
        }
    }
}

/**
 * What a source says beyond its kind: the element that plays a video or a sound (`player`), and whether a link
 * an `<a>` or an `<area>` follows opens another tab or window (`newTab`). Nothing for any other source.
 *
 * @return array{player?: string, newTab?: bool}
 */
function qs_source_extras(string $tag, array $params, ?string $parentTag, array $kind): array
{
    if ($kind['kind'] === 'media') {
        $player = in_array($tag, ['video', 'audio'], true) ? $tag
            : (in_array($parentTag, ['video', 'audio'], true) ? $parentTag : null);
        return $player !== null ? ['player' => $player] : [];
    }
    if ($kind['kind'] === 'link' && $kind['loads'] === 'click' && ($tag === 'a' || $tag === 'area')) {
        $target = is_string($params['target'] ?? null) ? strtolower(trim($params['target'])) : '';
        return ['newTab' => !in_array($target, ['', '_self', '_parent', '_top'], true)];
    }
    return [];
}

/**
 * What kind of source an element's attribute names and when a browser asks for it; null when it never does
 * (a `cite`, a `<link>` naming a relation a browser does not fetch, a `<base>`).
 *
 * @return array{kind: string, loads: string}|null
 */
function qs_source_kind(string $tag, string $attribute, array $params, ?string $parentTag, array $parentParams): ?array
{
    // `data` is an address on an <object> alone.
    if (in_array($attribute, ['cite', 'longdesc'], true) || $tag === 'base' || ($attribute === 'data' && $tag !== 'object')) {
        return null;
    }
    // A video or a sound waits for a press on play only when it says so and does not start by itself.
    $mediaLoads = static function (array $media): string {
        $preload = is_string($media['preload'] ?? null) ? strtolower(trim($media['preload'])) : '';
        $autoplay = isset($media['autoplay']) && $media['autoplay'] !== '' && $media['autoplay'] !== false;
        return ($preload === 'none' && !$autoplay) ? 'play' : 'load';
    };
    if ($attribute === 'ping' || $attribute === 'action' || $attribute === 'formaction') {
        return ['kind' => 'link', 'loads' => 'click'];
    }
    if ($attribute === 'background') {
        return ['kind' => 'picture', 'loads' => 'load'];
    }
    switch ($tag) {
        case 'a':
        case 'area':
            return ['kind' => 'link', 'loads' => 'click'];
        case 'img':
        case 'image':
        case 'use':
        case 'feimage':
        case 'input':
            return ['kind' => 'picture', 'loads' => 'load'];
        case 'video':
            return $attribute === 'poster' ? ['kind' => 'picture', 'loads' => 'load'] : ['kind' => 'media', 'loads' => $mediaLoads($params)];
        case 'audio':
            return ['kind' => 'media', 'loads' => $mediaLoads($params)];
        case 'source':
            if ($parentTag === 'video' || $parentTag === 'audio') {
                return ['kind' => 'media', 'loads' => $mediaLoads($parentParams)];
            }
            return ['kind' => 'picture', 'loads' => 'load'];
        case 'track':
            return ['kind' => 'media', 'loads' => ($parentTag === 'video' || $parentTag === 'audio') ? $mediaLoads($parentParams) : 'load'];
        case 'iframe':
        case 'frame':
        case 'embed':
        case 'object':
            return ['kind' => 'frame', 'loads' => 'load'];
        case 'script':
            return ['kind' => 'script', 'loads' => 'load'];
        case 'link':
            $rel = preg_split('/[ \t\n\f\r]+/', strtolower((string) ($params['rel'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
            if (in_array('stylesheet', $rel, true)) {
                return ['kind' => 'style', 'loads' => 'load'];
            }
            if (array_intersect($rel, ['icon', 'apple-touch-icon', 'apple-touch-icon-precomposed', 'mask-icon'])) {
                return ['kind' => 'picture', 'loads' => 'load'];
            }
            if (array_intersect($rel, ['preload', 'modulepreload', 'prefetch', 'prerender'])) {
                $as = ['font' => 'font', 'image' => 'picture', 'style' => 'style', 'script' => 'script', 'video' => 'media',
                       'audio' => 'media', 'track' => 'media', 'document' => 'frame'];
                $named = is_string($params['as'] ?? null) ? strtolower(trim($params['as'])) : '';
                return ['kind' => $as[$named] ?? (in_array('modulepreload', $rel, true) ? 'script' : 'link'), 'loads' => 'load'];
            }
            if (array_intersect($rel, ['preconnect', 'dns-prefetch', 'manifest'])) {
                return ['kind' => 'link', 'loads' => 'load'];
            }
            return null;
    }
    // Any other element: an address it links to waits for a click, one it loads is asked for with the page.
    return preg_match('/(?:^|:)href$/', $attribute) === 1
        ? ['kind' => 'link', 'loads' => 'click']
        : ['kind' => 'picture', 'loads' => 'load'];
}

/**
 * One address added to the list, classified; nothing is added for an address that asks no server for anything.
 *
 * @param array       $where  the entry's first fields (where it is drawn or written)
 * @param string|null $base   the folder a relative address is read from (a stylesheet's), or null: a structure's
 *                            relative address is composed against the site's base, as the renderer composes it
 */
function qs_sources_add(array &$out, array $where, string $written, array $kind, array $ctx, ?string $route, ?string $base = null): void
{
    // An address an attribute holds naming a word of the site: listed as each language draws it, once per distinct
    // address. The stylesheet and the head fill no word.
    $words = in_array($where['struct'] ?? null, ['stylesheet', 'head'], true) ? [] : qs_attribute_word_keys($written);
    if ($words !== []) {
        $drawn = [];
        foreach ($ctx['languages'] !== [] ? $ctx['languages'] : [qs_project_default_language()] as $lang) {
            $missing = false;
            $filled = preg_replace_callback('/' . QS_WORD_PLACEHOLDER . '/', static function (array $m) use ($lang, &$missing): string {
                $word = qs_translation_shown_word((string) $lang, $m[1]);
                if ($word === null || trim($word) === '') {
                    $missing = true;
                    return $m[0];
                }
                return $word;
            }, $written);
            if (!$missing) {
                $drawn[$filled][] = (string) $lang;
            }
        }
        $extra = ['word' => implode(' ', $words)];
        if ($drawn === []) {
            qs_sources_add_one($out, $where, $written, $kind + $extra + ['languages' => []], $ctx, $route, $base, true);
        }
        foreach ($drawn as $filled => $langs) {
            qs_sources_add_one($out, $where, (string) $filled, $kind + $extra + ['languages' => $langs], $ctx, $route, $base, false);
        }
        return;
    }
    qs_sources_add_one($out, $where, $written, $kind, $ctx, $route, $base, false);
}

/** One address added, classified (qs_sources_add()); $unknown: a value no language gives decides where it leads. */
function qs_sources_add_one(array &$out, array $where, string $written, array $kind, array $ctx, ?string $route, ?string $base, bool $unknown): void
{
    $address = qs_address_trim($written);
    $form = qs_address_form($address);
    if (in_array($form['form'], ['empty', 'fragment', 'scheme'], true)) {
        return;
    }
    $row = str_contains($address, '{{row:');
    $dynamic = qs_source_address_is_dynamic($address);
    if ($row && str_contains($form['host'] ?? '', '{{row:')) {
        $form['host'] = null;
        $unknown = true;
    }
    // An address that starts with a value written later (a run-time value, or a slot of a component read in its
    // own file): where it leads is not known here. A system value ({{__lang}}, the language switch) is the site's.
    $unknown = $unknown || preg_match('/^\{\{(?!__)/', $address) === 1;
    $outside = $unknown ? null : ($form['form'] === 'absolute' && !in_array($form['host'], $ctx['siteHosts'], true));
    $out[] = $where + [
        'address' => $address,
        'host'    => $form['host'],
        'outside' => $outside,
        'origin'  => $outside === false ? qs_source_origin($address, $form, $ctx, $base) : null,
        'kind'    => $kind['kind'],
        'loads'   => $kind['loads'],
        'dynamic' => $dynamic,
        'apiHost' => $dynamic ? qs_source_api_host($address, $route, $ctx) : null,
    ] + array_diff_key($kind, ['kind' => true, 'loads' => true]);
}

/** Whether a written address contains a request-time value. */
function qs_source_address_is_dynamic(string $address): bool
{
    return str_contains($address, '{{param:') || str_contains($address, '{{resolved:')
        || str_contains($address, '{{row:');
}

/** Where an internal address comes from (QS_SOURCE_ORIGINS). */
function qs_source_origin(string $address, array $form, array $ctx, ?string $base): string
{
    // The language switch: this page's own address in another language.
    if (strncmp($address, '{{__current_page', 16) === 0) {
        return 'page';
    }
    if ($form['form'] === 'absolute') {
        $rest = preg_replace('~^(?:[a-z][a-z0-9+.-]*:)?//[^/?#]*~i', '', $address);
        $path = $rest === '' ? '/' : (string) $rest;
    } elseif ($form['form'] === 'root') {
        $path = $address;
    } elseif ($base !== null) {
        // Read from a file's own folder (a stylesheet's `../assets/…`): each `..` goes one folder up.
        $segments = array_values(array_filter(explode('/', $base), 'strlen'));
        foreach (explode('/', (string) preg_replace('/[?#].*$/s', '', $address)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.' && $segment !== '') {
                $segments[] = $segment;
            }
        }
        $path = '/' . implode('/', $segments);
    } else {
        $path = '/' . ltrim((string) preg_replace('~^(?:\./)+~', '', $address), '/');
    }
    $path = (string) preg_replace('/[?#].*$/s', '', $path);
    if (strncmp($path, '/assets/', 8) === 0) {
        return 'media';
    }
    if (strncmp($path, '/style/', 7) === 0 || strncmp($path, '/scripts/', 9) === 0) {
        return 'engine';
    }
    $segments = array_values(array_filter(explode('/', $path), 'strlen'));
    // A first segment naming a language, one of the project's or the page's own ({{__lang}}), is no part of the route.
    if ($segments !== [] && (in_array($segments[0], $ctx['languages'], true) || $segments[0] === '{{__lang}}')) {
        array_shift($segments);
    }
    if ($segments === []) {
        return 'page';
    }
    foreach ($ctx['routes'] as $route) {
        $parts = explode('/', (string) $route);
        if (count($parts) !== count($segments)) {
            continue;
        }
        $same = true;
        foreach ($parts as $i => $part) {
            // A route's `:name` segment takes any value.
            if ($part !== $segments[$i] && ($part === '' || $part[0] !== ':')) {
                $same = false;
                break;
            }
        }
        if ($same) {
            return 'page';
        }
    }
    return 'other';
}

/**
 * The server of the API whose answer fills an address: a {{resolved:NAME…}} whose NAME a resolver of the page's
 * route exposes, when that resolver's API is registered with an absolute address. Null otherwise.
 */
function qs_source_api_host(string $address, ?string $route, array $ctx): ?string
{
    if ($route === null || preg_match_all('/\{\{resolved:([a-zA-Z_][a-zA-Z0-9_]*)/', $address, $m) < 1) {
        return null;
    }
    foreach (qs_resolver_normalize_entry($ctx['resolvers'][$route] ?? null) as $resolver) {
        $expose = is_array($resolver['expose'] ?? null) ? $resolver['expose'] : [];
        $endpoint = is_string($resolver['endpoint'] ?? null) ? $resolver['endpoint'] : '';
        if (!array_intersect($m[1], array_map('strval', array_keys($expose))) || strncmp($endpoint, '@', 1) !== 0) {
            continue;
        }
        $apiId = explode('/', substr($endpoint, 1), 2)[0];
        $baseUrl = $ctx['apis'][$apiId]['baseUrl'] ?? null;
        if (is_string($baseUrl)) {
            return qs_address_form(qs_address_trim($baseUrl))['host'];
        }
    }
    return null;
}

/** The stylesheet's sources: each `url()` and `@import`, with the rule that names it. */
function qs_sources_of_stylesheet(string $css, array $ctx, array &$out): void
{
    foreach ((new CssParser($css))->listAddresses() as $found) {
        $kind = $found['atRule'] === '@import' ? 'style' : ($found['atRule'] === '@font-face' ? 'font' : 'picture');
        qs_sources_add($out, [
            'struct' => 'stylesheet', 'node' => null, 'component' => null, 'componentNode' => null,
            'element' => null, 'attribute' => null,
            'selector' => $found['selector'], 'property' => $found['property'], 'media' => $found['media'], 'atRule' => $found['atRule'],
        ], $found['address'], ['kind' => $kind, 'loads' => 'load'], $ctx, null, '/style/');
    }
}

/**
 * The head's sources, the same on every page but the link-preview picture: the stylesheet's link, the icon when
 * a page links it, the site's link-preview picture and each page's own (asked for by another site, when a link
 * to the page is shared there).
 */
function qs_sources_of_head(string $projectPath, ?string $contentPath, array $ctx, array &$out): void
{
    $where = ['struct' => 'head', 'node' => null, 'component' => null, 'componentNode' => null];
    qs_sources_add($out, $where + ['element' => 'link', 'attribute' => 'href'], '/style/style.css',
        ['kind' => 'style', 'loads' => 'load'], $ctx, null);
    $icon = qs_page_icon_path();
    if ($contentPath === null || qs_page_icon_linked($icon, $contentPath)) {
        qs_sources_add($out, $where + ['element' => 'link', 'attribute' => 'href'], $icon, ['kind' => 'picture', 'loads' => 'load'], $ctx, null);
    }
    $social = qs_social_values_read($projectPath);
    $pictures = [];
    if (is_string($social['site']['picture'] ?? null) && $social['site']['picture'] !== '') {
        $pictures[] = [null, $social['site']['picture']];
    }
    foreach (is_array($social['pages'] ?? null) ? $social['pages'] : [] as $route => $page) {
        if (is_array($page) && is_string($page['picture'] ?? null) && $page['picture'] !== '') {
            $pictures[] = [(string) $route, $page['picture']];
        }
    }
    foreach ($pictures as [$route, $picture]) {
        qs_sources_add($out, $where + ['element' => 'meta', 'attribute' => 'content', 'page' => $route],
            '/assets/' . ltrim($picture, '/'), ['kind' => 'picture', 'loads' => 'share'], $ctx, null);
    }
}

/**
 * Each server the sources name, in the order they first name it: how the site declares it (null: not declared),
 * how many sources name it, by kind, and when they are asked for.
 *
 * @param array<string, string> $declared server name => its declaration
 */
function qs_sources_hosts(array $sources, array $declared): array
{
    $hosts = [];
    foreach ($sources as $source) {
        $host = $source['host'] ?? null;
        if (!is_string($host) || $host === '') {
            continue;
        }
        if (!isset($hosts[$host])) {
            $hosts[$host] = ['host' => $host, 'declared' => $declared[$host] ?? null, 'outside' => $source['outside'],
                             'sources' => 0, 'kinds' => [], 'loads' => [], 'structs' => []];
        }
        $hosts[$host]['sources']++;
        $hosts[$host]['kinds'][$source['kind']] = ($hosts[$host]['kinds'][$source['kind']] ?? 0) + 1;
        if (!in_array($source['loads'], $hosts[$host]['loads'], true)) {
            $hosts[$host]['loads'][] = $source['loads'];
        }
        if (!in_array($source['struct'], $hosts[$host]['structs'], true)) {
            $hosts[$host]['structs'][] = $source['struct'];
        }
    }
    foreach ($hosts as &$host) {
        // In the order of QS_SOURCE_LOADS, so the answer does not depend on which source came first.
        $host['loads'] = array_values(array_intersect(QS_SOURCE_LOADS, $host['loads']));
    }
    unset($host);
    return array_values($hosts);
}

/** The counts: internal, outside, run-time, and the outside ones by kind (a build's confirmation reads them). */
function qs_sources_counts(array $sources): array
{
    $counts = ['sources' => count($sources), 'internal' => 0, 'outside' => 0, 'unknown' => 0, 'dynamic' => 0,
               'outsideByKind' => [], 'internalByOrigin' => []];
    foreach ($sources as $source) {
        if (!empty($source['dynamic'])) {
            $counts['dynamic']++;
        }
        if ($source['outside'] === true) {
            $counts['outside']++;
            $counts['outsideByKind'][$source['kind']] = ($counts['outsideByKind'][$source['kind']] ?? 0) + 1;
        } elseif ($source['outside'] === false) {
            $counts['internal']++;
            $counts['internalByOrigin'][$source['origin']] = ($counts['internalByOrigin'][$source['origin']] ?? 0) + 1;
        } else {
            $counts['unknown']++;
        }
    }
    return $counts;
}
