<?php
/**
 * template-from-project.php — writes a site template from a project: the project's own site as plain command steps,
 * so that *Start from a template* makes that site again on any project. One of the tools in this folder (see its
 * README.md); the launcher, tools.php, lists it by the three lines below.
 *
 * @qs-tool   template-from-project
 * @qs-line   Write a site template from a project (--check: say whether the template still matches it)
 * @qs-usage  <project-id> <template-id> [--from=<projects folder>] [--deployment=<file>] [--check]
 *
 *   php secure/tools/template-from-project.php <project> <template>          write the template and its photos
 *   php secure/tools/template-from-project.php <project> <template> --check  write nothing: is the template current?
 *
 *   --from=<folder>      read the project from that projects folder (another installation's), not this one's
 *   --deployment=<file>  also write the project's own settings the template leaves out, as a step list, to that file
 *
 * WHAT IT READS. The project's own files, read from disk and never written: config.php (its languages, its favicon, its
 * theme), routes.php, every structure under templates/model/json/ (its pages, its components, its menu and footer), its
 * words (translate/<lang>.json), its stylesheet (public/style/style.css), its pictures with their alt keys
 * (data/assets_metadata.json, in the order they came), and its privacy and consent settings (data/privacy.json,
 * data/consent.json).
 *
 * WHAT IT WRITES. <secure>/admin/workflows/templates/<template>.json, the template, and the project's pictures copied
 * into templates/photos/ under their own names (a picture of the template's no longer named is removed; another
 * template's never). The steps, in order:
 *   - addRoute for every address but home and 404, parents first;
 *   - uploadAsset (templatePhoto) for every picture, with its alt key; editFavicon when the favicon is one of them;
 *   - editStructure for every component (each after those it calls), the menu, the footer and every page, whole. The
 *     two components a run's options make, lang-switch (Update Language Switch) and theme-switch (Theme Switch Button),
 *     are left to the run: a call to either carries the option's `$if`, and so does a native <details> whose content
 *     is its <summary> and that call alone. A page a policy generator wrote is sent as its wrapper (every node the
 *     generator marks, `generatedBy`, left out), the generator writing its blocks again at the end;
 *   - setTranslationKeys: each language's words whole (`replace`, keeping what Fresh Start keeps; the command brings
 *     default.json along with the default language). The groups the privacy and consent registries own (`privacy`,
 *     `consent`) are left to them: their commands and the generators write them;
 *   - editStyles with the stylesheet, its `:root` and `[data-theme="dark"]` blocks emptied (`preservePalette` false: the
 *     palette of the site it replaces is not kept), then setRootVariables with
 *     each palette (the dark one under the dark-mode option), so the blocks are written back where they stood; then
 *     setThemeMode;
 *   - the privacy settings a copy of the site may carry (the cookie section, the servers), then each policy generator.
 *     Every structure, word list and the stylesheet is the template's data, read by a whole-value placeholder
 *     (`{{pages.home}}`): written inline in a step, a page quoting a placeholder as text would have it filled by the run.
 *
 * WHAT A COPY DOES NOT CARRY. A template makes a site for someone else, so the facts about who runs THIS site stay out
 * of it: the operator, the servers' logs, the supervisory authority. A server the operator declared as their own is,
 * on a copy, someone else's: the template declares it a third party. With --deployment, those settings (the operator,
 * the logs, the authority, the operator's own servers as their own) are written as a step list in a template's shape,
 * for the project's own site to run after the template, followed by the privacy page's generator.
 *
 * WHAT IT REFUSES, saying why and writing nothing: a project holding something no step of a template can make (a file
 * that is not a picture among its media, aliases, an unsupported API, a per-route layout, a consent layer, a declared collected
 * datum, a setting of config.php no command writes, a project snippet, a data or config file it does not know); a
 * picture whose name is not a template photo's (lowercase letters, digits and hyphens, led by the template's id); a
 * structure or a word holding `$if`, `$each` or a starting word, which a run would read as its own.
 *
 * WHY THIS IS A SCRIPT AND NOT A COMMAND. It writes files QuickSite itself ships, for the whole installation: no
 * project role can express that. It is run by whoever maintains a template made from a site, after the site changes.
 * The template's head (its icon, its name's key, its kind) is kept from the file when there is one; a new file gets
 * the project's name and the kind `general`, for the maintainer to set once.
 *
 * Exit codes: 0 = written, or --check found the template current; 1 = refused (see lib/cli.php); 2 = written but a
 * picture has no record in templates/photos/photos.json, or --check found the template or a photo not current.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/lib/cli.php';
require_once SECURE_FOLDER_PATH . '/src/functions/filePolicy.php'; // qs_is_template_photo_name()
require_once SECURE_FOLDER_PATH . '/src/functions/resolverHelpers.php';

/** The components a run's options make, each with the option's condition: a template never writes them itself. */
const QS_TFP_OPTION_COMPONENTS = ['lang-switch' => 'param.multilingual === true', 'theme-switch' => 'param.darkMode === true'];
/** The word groups the privacy and consent registries own, written by their commands and the generators. */
const QS_TFP_OWNED_WORDS = ['privacy', 'consent'];
/** What a reset of the words keeps (Fresh Start's own `keep`): a template's words sent whole keep the same. */
const QS_TFP_KEEP = ['consent', 'storage.desc', 'privacy.collected', 'privacy.policy'];
/** The settings of config.php a template makes again; any other is refused. */
const QS_TFP_SETTINGS = ['LANGUAGE_DEFAULT', 'LANGUAGES_SUPPORTED', 'FAVICON_PATH', 'THEME_MODE_ENABLED', 'THEME_DEFAULT', 'THEME_USER_TOGGLE_ENABLED'];

$help = "QuickSite — a site template from a project\n\n"
    . '  php ' . basename(__FILE__) . " <project> <template>                 write the template and its photos\n"
    . '  php ' . basename(__FILE__) . " <project> <template> --check         write nothing: is the template current?\n"
    . "  --from=<folder>      read the project from that projects folder, not this installation's\n"
    . "  --deployment=<file>  also write the project's own settings the template leaves out, as a step list\n\n"
    . "Writes <secure>/admin/workflows/templates/<template>.json and its photos from the project's own files.\n";

// ── Options ──────────────────────────────────────────────────────────────────

$args = array_slice($argv ?? [], 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo $help;
    exit(QS_TOOL_EXIT_OK);
}
$positional = [];
$opt = ['from' => SECURE_FOLDER_PATH . '/projects', 'deployment' => null, 'check' => false];
foreach ($args as $arg) {
    if ($arg === '--check') {
        $opt['check'] = true;
    } elseif (preg_match('/^--(from|deployment)=(.+)$/s', $arg, $m)) {
        $opt[$m[1]] = $m[2];
    } elseif (str_starts_with($arg, '-')) {
        qs_tool_refuse('Unknown option: ' . $arg . ' (see --help)');
    } else {
        $positional[] = $arg;
    }
}
if (count($positional) !== 2) {
    qs_tool_refuse('Give the project\'s id and the template\'s id (see --help)');
}
[$projectId, $templateId] = $positional;
foreach (['project' => $projectId, 'template' => $templateId] as $what => $id) {
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $id) || strlen($id) > 64) {
        qs_tool_refuse("The $what's id is lowercase letters, digits and hyphens: $id");
    }
}
$project = rtrim(str_replace('\\', '/', $opt['from']), '/') . '/' . $projectId;
if (!is_file("$project/config.php") || !is_file("$project/routes.php")) {
    qs_tool_refuse("No project $projectId in " . $opt['from']);
}
// Below, the project's config.php and routes.php are run.
qs_tool_own_clone_only($project);
$templatesDir = SECURE_FOLDER_PATH . '/admin/workflows/templates';
$photosDir = "$templatesDir/photos";

// ── Reading the project ──────────────────────────────────────────────────────

function qs_tfp_json(string $file) {
    $v = json_decode((string) @file_get_contents($file), true);
    if (!is_array($v)) {
        qs_tool_refuse("Not a JSON file: $file");
    }
    return $v;
}

/** The routes of a routes.php tree, parents before children, in the tree's order. */
function qs_tfp_routes(array $tree, string $prefix = ''): array {
    $out = [];
    foreach ($tree as $name => $children) {
        $route = $prefix === '' ? (string) $name : "$prefix/$name";
        $out[] = $route;
        foreach (qs_tfp_routes(is_array($children) ? $children : [], $route) as $r) $out[] = $r;
    }
    return $out;
}

/** Copy only fields the template commands can recreate. */
function qs_tfp_fields(array $record, array $fields, string $where): array {
    $extra = array_diff(array_keys($record), $fields);
    if ($extra !== []) qs_tool_refuse("$where has unsupported field " . reset($extra));
    return $record;
}

function qs_tfp_public_auth($auth, string $where): void {
    if ($auth !== null && $auth !== [] && $auth !== ['type' => 'none']) {
        qs_tool_refuse("$where has credentials or unsupported authentication");
    }
}

/** Registry definitions precede the resolvers. Installation help gets its binding when applied. */
function qs_tfp_data_steps(string $project, array $routes): array {
    $file = "$project/data/route-resolvers.json";
    $sidecar = is_file($file) ? qs_tfp_json($file) : [];
    $file = "$project/data/api-endpoints.json";
    $registry = is_file($file) ? qs_tfp_json($file) : [];
    qs_tfp_fields($registry, ['version', 'updated', 'apis'], 'data/api-endpoints.json');
    $apis = $registry['apis'] ?? [];
    if (!is_array($apis)) qs_tool_refuse('data/api-endpoints.json has an invalid API list');
    if ($sidecar === [] && $apis === []) return [];

    $manager = is_file($file) ? new ApiEndpointManager($project) : null;
    $resolvers = [];
    $bindings = [];
    $ordinary = [];
    $usesHelp = false;
    foreach ($sidecar as $route => $entry) {
        $route = (string) $route;
        if (!in_array($route, $routes, true)) qs_tool_refuse("Resolver route $route does not exist");
        if (!is_array($entry) || $entry === []) qs_tool_refuse("Resolver entry on $route is not a configuration");
        $list = qs_resolver_is_array_shape($entry);
        $slots = $list ? $entry : [$entry];
        foreach ($slots as $index => &$slot) {
            $where = "Resolver $route at slot $index";
            if (!is_array($slot)) qs_tool_refuse("$where is not a configuration");
            if (($slot['kind'] ?? 'data') !== 'data') qs_tool_refuse("$where has unsupported kind " . (string) ($slot['kind'] ?? ''));
            qs_tfp_fields($slot, ['kind', 'endpoint', 'buildEndpoint', 'inputs', 'expose', 'delivery', 'cacheTTL', 'onMiss'], $where);
            foreach ((array) ($slot['inputs'] ?? []) as $name => $input) {
                if (is_string($input) && str_starts_with($input, 'session:')) {
                    qs_tool_refuse("$where uses a private session input named $name");
                }
            }
            $ref = $slot['endpoint'] ?? null;
            $usesHelp = $usesHelp || $ref === QS_INSTALLATION_HELP;
            if ($manager === null && (($ref !== null && $ref !== QS_INSTALLATION_HELP) || isset($slot['buildEndpoint']))) {
                qs_tool_refuse("$where names a source but data/api-endpoints.json is missing");
            }
            if (is_string($ref) && $ref !== QS_INSTALLATION_HELP) {
                [$apiId, $endpointId] = array_pad(explode('/', ltrim($ref, '@'), 2), 2, null);
                $endpoint = $manager->getEndpoint($endpointId ?? $apiId, $endpointId === null ? null : $apiId);
                if ($endpoint !== null) $ordinary['@' . $endpoint['apiId'] . '/' . $endpoint['id']] = true;
            }
        }
        unset($slot);
        $errors = validateResolverConfigs($slots, $manager);
        if ($errors !== []) {
            $error = $errors[0];
            $endpoint = $slots[$error['resolverIndex'] ?? 0]['endpoint'] ?? '';
            $source = is_string($endpoint) && preg_match('~^@?[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)?$~D', $endpoint)
                ? " ($endpoint)" : '';
            qs_tool_refuse("Resolver on $route$source cannot be exported: " . $error['field'] . ' ' . $error['reason']);
        }
        foreach ($slots as &$slot) {
            if (isset($slot['buildEndpoint'])) {
                $bindings[$slot['buildEndpoint']] = true;
                unset($slot['buildEndpoint']);
            }
        }
        unset($slot);
        qs_tfp_run_reads($slots, "Resolvers on $route", true);
        $resolvers[] = ['command' => 'setRouteResolver', 'params' => ['route' => $route, 'resolver' => $list ? $slots : $slots[0]]];
    }
    $steps = [];
    foreach ($apis as $apiId => $api) {
        $where = "API $apiId";
        if (!is_array($api)) qs_tool_refuse("$where is not a configuration");
        qs_tfp_fields($api, ['name', 'description', 'baseUrl', 'auth', 'endpoints', 'created', 'updated'], $where);
        qs_tfp_public_auth($api['auth'] ?? null, $where);
        $base = $api['baseUrl'] ?? '';
        $url = is_string($base) && filter_var($base, FILTER_VALIDATE_URL) ? parse_url($base) : false;
        if (!$url || !in_array(strtolower($url['scheme']), ['http', 'https'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url))) {
            qs_tool_refuse("$where has an unsupported base URL");
        }
        $endpoints = $api['endpoints'] ?? [];
        if (!is_array($endpoints) || !array_is_list($endpoints)) qs_tool_refuse("$where has an invalid endpoint list");
        $export = [];
        $hasBinding = false;
        foreach ($endpoints as $endpoint) {
            if (!is_array($endpoint) || !is_string($endpoint['id'] ?? null)) qs_tool_refuse("$where has an invalid endpoint");
            $ref = "@$apiId/" . $endpoint['id'];
            qs_tfp_fields($endpoint, ['id', 'name', 'description', 'path', 'method', 'auth', 'callableFrom', 'parameters',
                'responseSchema', 'requestSchema', 'responseBindings', 'headers', 'created', 'updated'], "Endpoint $ref");
            $endpointAuth = $endpoint['auth'] ?? null;
            if (!in_array($endpointAuth, ['', 'none', 'inherit', 'required'], true)) {
                qs_tfp_public_auth($endpointAuth, "Endpoint $ref");
            }
            if (!empty($endpoint['headers'])) qs_tool_refuse("Endpoint $ref has custom headers");
            if (strtoupper((string) ($endpoint['method'] ?? '')) !== 'GET'
                || qs_api_effective_callable_from($api, $endpoint) === 'client') {
                qs_tool_refuse("Endpoint $ref must be a server-callable GET");
            }
            if (isset($bindings[$ref])) {
                if (isset($ordinary[$ref])) qs_tool_refuse("Endpoint $ref also serves an ordinary resolver");
                $hasBinding = true;
                continue;
            }
            if (str_contains((string) ($endpoint['path'] ?? ''), '?')) {
                qs_tool_refuse("Endpoint $ref has a fixed query in its path, which can hold a key: give its values as the resolver's inputs");
            }
            unset($endpoint['created'], $endpoint['updated']);
            $export[] = $endpoint;
        }
        if ($hasBinding) {
            if ($export !== []) qs_tool_refuse("$where mixes an installation help binding with other endpoints");
            continue;
        }
        if ($usesHelp && $apiId === 'reference') {
            qs_tool_refuse("$where uses the id reserved for this template's installation help binding");
        }
        $steps[] = ['command' => 'addApi', 'params' => ['apiId' => (string) $apiId, 'name' => $api['name'] ?? $apiId,
            'baseUrl' => $base, 'description' => $api['description'] ?? '', 'auth' => ['type' => 'none']]];
        if ($export !== []) $steps[] = ['command' => 'editApi', 'params' => ['apiId' => (string) $apiId, 'endpoints' => $export]];
    }
    qs_tfp_run_reads($steps, 'The API registry', true);
    return array_merge($steps, $resolvers);
}

/** The components a structure calls, by name. */
function qs_tfp_calls($node, array &$out): void {
    if (!is_array($node)) return;
    if (is_string($node['component'] ?? null)) $out[$node['component']] = true;
    foreach ($node as $v) if (is_array($v)) qs_tfp_calls($v, $out);
}

/** Whether a structure holds a node a policy generator wrote. */
function qs_tfp_generated($node): bool {
    if (!is_array($node)) return false;
    if (isset($node['generatedBy'])) return true;
    foreach ($node as $v) if (is_array($v) && qs_tfp_generated($v)) return true;
    return false;
}

/** A structure without the nodes a policy generator wrote. */
function qs_tfp_without_generated($node) {
    if (!is_array($node)) return $node;
    $list = array_is_list($node);
    $out = [];
    foreach ($node as $k => $v) {
        if (is_array($v) && isset($v['generatedBy'])) continue;
        $out[$k] = qs_tfp_without_generated($v);
    }
    return $list ? array_values($out) : $out;
}

/**
 * A structure whose calls to an option component carry the option's `$if`; a native <details> whose children are its
 * <summary> and one such call alone carries it instead (it discloses that call and nothing else).
 */
function qs_tfp_option_ifs($node) {
    if (!is_array($node)) return $node;
    if (is_string($node['component'] ?? null) && isset(QS_TFP_OPTION_COMPONENTS[$node['component']])) {
        return ['$if' => QS_TFP_OPTION_COMPONENTS[$node['component']]] + $node;
    }
    if (($node['tag'] ?? '') === 'details' && is_array($node['children'] ?? null)) {
        $rest = array_values(array_filter($node['children'], static fn($c) => !(is_array($c) && ($c['tag'] ?? '') === 'summary')));
        if (count($rest) === 1 && is_string($rest[0]['component'] ?? null) && isset(QS_TFP_OPTION_COMPONENTS[$rest[0]['component']])) {
            return ['$if' => QS_TFP_OPTION_COMPONENTS[$rest[0]['component']]] + $node;
        }
    }
    foreach ($node as $k => $v) if (is_array($v)) $node[$k] = qs_tfp_option_ifs($v);
    return $node;
}

/** What a run would read as its own in a project's content: a `$if` or `$each` key, or a starting word. */
function qs_tfp_run_reads($value, string $where, bool $inline = false): void {
    if (is_string($value)) {
        if ($inline && str_contains($value, '{{')) qs_tool_refuse("$where holds an inline workflow placeholder");
        if (str_contains($value, '{{startingWord:')) qs_tool_refuse("$where holds a starting word ({{startingWord:…}}), which a template's run would fill");
        return;
    }
    if (!is_array($value)) return;
    foreach ($value as $k => $v) {
        if ($k === '$if' || $k === '$each') qs_tool_refuse("$where holds a $k key, which a template's run would read as its own");
        qs_tfp_run_reads($v, $where, $inline);
    }
}

/** A top-level block's custom properties and the stylesheet with that block's body emptied. */
function qs_tfp_palette(string $css, string $selector): array {
    $at = 0;
    while (($p = strpos($css, $selector, $at)) !== false) {
        $before = $p === 0 ? "\n" : $css[$p - 1];
        $open = strpos($css, '{', $p);
        if (($before === "\n" || $before === '}') && $open !== false
            && trim(substr($css, $p + strlen($selector), $open - $p - strlen($selector))) === '') {
            $close = strpos($css, '}', $open);
            $vars = [];
            preg_match_all('/(--[A-Za-z0-9_-]+)\s*:\s*([^;]+);/', substr($css, $open + 1, $close - $open - 1), $m, PREG_SET_ORDER);
            foreach ($m as $d) $vars[$d[1]] = trim($d[2]);
            return [$vars, substr($css, 0, $open + 1) . "\n" . substr($css, $close)];
        }
        $at = $p + 1;
    }
    return [[], $css];
}

// What no step of a template can make: refused, never left out unsaid.
$config = (static fn(string $f) => include $f)("$project/config.php");
if (!is_array($config)) qs_tool_refuse("$projectId's config.php is not a settings list");
foreach (array_keys($config) as $key) {
    if (!in_array($key, QS_TFP_SETTINGS, true)) qs_tool_refuse("$projectId's config.php sets $key, which no step of a template writes");
}
foreach (glob("$project/data/*") ?: [] as $f) {
    $name = basename($f);
    if (str_ends_with($name, '.lock')) continue;
    if (!in_array($name, ['aliases.json', 'api-endpoints.json', 'assets_metadata.json', 'consent.json', 'privacy.json', 'route-resolvers.json'], true)) {
        qs_tool_refuse("$projectId holds data/$name, which a template does not carry");
    }
}
foreach (glob("$project/config/*") ?: [] as $f) {
    $name = basename($f);
    if (!str_ends_with($name, '.lock') && !in_array($name, ['project.json', 'route-layout.json'], true)) {
        qs_tool_refuse("$projectId holds config/$name, which a template does not carry");
    }
}
if (glob("$project/snippets/*") ?: []) qs_tool_refuse("$projectId holds snippets of its own, which a template does not carry");
if (is_file("$project/data/aliases.json") && qs_tfp_json("$project/data/aliases.json") !== []) qs_tool_refuse("$projectId holds aliases, which a template does not carry");
if (is_file("$project/config/route-layout.json") && (qs_tfp_json("$project/config/route-layout.json")['routes'] ?? []) !== []) qs_tool_refuse("$projectId sets a layout per route, which a template does not carry");
$privacy = is_file("$project/data/privacy.json") ? qs_tfp_json("$project/data/privacy.json") : [];
$consent = is_file("$project/data/consent.json") ? qs_tfp_json("$project/data/consent.json") : [];
if (!empty($consent['enabled'])) qs_tool_refuse("$projectId has a consent layer, which a template does not carry");
if (($privacy['collectedData'] ?? []) !== [] || ($privacy['mappings'] ?? []) !== []) qs_tool_refuse("$projectId declares collected data, which a template does not carry");

$langs = array_values((array) ($config['LANGUAGES_SUPPORTED'] ?? [$config['LANGUAGE_DEFAULT'] ?? 'en']));
$routes = qs_tfp_routes((static fn(string $f) => include $f)("$project/routes.php"));
$model = "$project/templates/model/json";
$steps = [];
$data = [];

// 1. The addresses, parents first: every project has home and 404 already.
foreach ($routes as $r) {
    if ($r !== 'home' && $r !== '404') $steps[] = ['command' => 'addRoute', 'params' => ['route' => $r]];
}

array_push($steps, ...qs_tfp_data_steps($project, array_merge($routes, ['404'])));

// 2. The pictures, in the order they came, each with its alt key; the favicon.
$pictures = [];
foreach (is_file("$project/data/assets_metadata.json") ? qs_tfp_json("$project/data/assets_metadata.json") : [] as $rel => $meta) {
    $rel = (string) $rel;
    if (!str_starts_with($rel, 'images/')) qs_tool_refuse("$projectId holds $rel: a template brings pictures alone");
    $name = substr($rel, 7);
    if (!qs_is_template_photo_name($name) || !str_starts_with($name, "$templateId-")) {
        qs_tool_refuse("The picture $name is no template photo's name: lowercase letters, digits and hyphens, led by \"$templateId-\"");
    }
    if (!is_file("$project/public/assets/images/$name")) qs_tool_refuse("The picture $name is recorded but not there");
    $params = ['templatePhoto' => $name];
    if (is_string($meta['alt'] ?? null) && $meta['alt'] !== '') $params['alt'] = $meta['alt'];
    $steps[] = ['command' => 'uploadAsset', 'params' => $params];
    $pictures[$name] = "$project/public/assets/images/$name";
}
foreach (['images', 'videos', 'audio', 'font'] as $kind) {
    foreach (glob("$project/public/assets/$kind/*") ?: [] as $f) {
        if (!isset($pictures[basename($f)])) qs_tool_refuse("$projectId holds assets/$kind/" . basename($f) . ', which its media list does not record: a template brings recorded pictures alone');
    }
}
$favicon = basename((string) ($config['FAVICON_PATH'] ?? ''));
if ($favicon !== '' && isset($pictures[$favicon])) $steps[] = ['command' => 'editFavicon', 'params' => ['imageName' => $favicon]];

// 3. The components, each after those it calls; the run's option components are the run's.
$components = [];
foreach (glob("$model/components/*.json") ?: [] as $f) $components[basename($f, '.json')] = qs_tfp_json($f);
ksort($components);
$order = [];
$visit = static function (string $c) use (&$visit, &$order, $components): void {
    if (isset($order[$c]) || !isset($components[$c])) return;
    $order[$c] = false;
    $calls = [];
    qs_tfp_calls($components[$c], $calls);
    foreach (array_keys($calls) as $d) $visit($d);
    unset($order[$c]);
    $order[$c] = true;
};
foreach (array_keys($components) as $c) $visit($c);
foreach (array_keys($order) as $c) {
    if (isset(QS_TFP_OPTION_COMPONENTS[$c])) continue;
    qs_tfp_run_reads($components[$c], "The component $c");
    $data['components'][$c] = qs_tfp_option_ifs($components[$c]);
    $steps[] = ['command' => 'editStructure', 'params' => ['type' => 'component', 'name' => $c, 'structure' => "{{components.$c}}"]];
}

// 4. The menu, the footer and every page.
foreach (['menu', 'footer'] as $part) {
    if (!is_file("$model/$part.json")) continue;
    $structure = qs_tfp_json("$model/$part.json");
    qs_tfp_run_reads($structure, "The $part");
    $data[$part] = qs_tfp_option_ifs($structure);
    $steps[] = ['command' => 'editStructure', 'params' => ['type' => $part, 'structure' => '{{' . $part . '}}']];
}
$policy = [];
foreach (['generateCookiePolicy' => trim((string) ($consent['policyRoute'] ?? ''), '/'), 'generatePrivacyPolicy' => trim((string) ($privacy['privacyRoute'] ?? ''), '/')] as $generator => $route) {
    if ($route !== '') $policy[$route] = $generator;
}
$generators = [];
foreach (array_merge($routes, ['404']) as $r) {
    $file = "$model/pages/$r/" . basename($r) . '.json';
    if (!is_file($file)) continue;
    $page = qs_tfp_json($file);
    qs_tfp_run_reads($page, "The page $r");
    if (isset($policy[$r]) && qs_tfp_generated($page)) {
        $page = qs_tfp_without_generated($page);
        $generators[$policy[$r]] = $r;
    }
    $data['pages'][$r] = qs_tfp_option_ifs($page);
    $steps[] = ['command' => 'editStructure', 'params' => ['type' => 'page', 'name' => $r, 'structure' => "{{pages.$r}}"]];
}

// 5. The words, each language whole but the registries' groups.
foreach ($langs as $l) {
    $words = qs_tfp_json("$project/translate/$l.json");
    foreach (QS_TFP_OWNED_WORDS as $group) unset($words[$group]);
    qs_tfp_run_reads($words, "The words of $l");
    $data['texts'][$l] = $words;
}
foreach (['param.multilingual === true' => 'param.languages', 'param.multilingual !== true' => 'param.language'] as $condition => $each) {
    $steps[] = ['command' => 'setTranslationKeys', 'condition' => $condition, 'forEach' => $each, 'filter' => '{{$value}} in {{template.languages}}',
        'params' => ['language' => '{{$value}}', 'translations' => '{{texts.{{$value}}}}', 'replace' => true, 'keep' => QS_TFP_KEEP]];
}

// 6. The stylesheet, its palette apart; the theme.
$css = str_replace("\r\n", "\n", (string) @file_get_contents("$project/public/style/style.css"));
[$light, $css] = qs_tfp_palette($css, ':root');
[$dark, $css] = qs_tfp_palette($css, '[data-theme="dark"]');
$data['styles'] = $css;
$data['light'] = $light;
$data['dark'] = $dark;
$steps[] = ['command' => 'editStyles', 'params' => ['content' => '{{styles}}', 'preservePalette' => false]];
if ($light !== []) $steps[] = ['command' => 'setRootVariables', 'params' => ['variables' => '{{light}}']];
if ($dark !== []) $steps[] = ['command' => 'setRootVariables', 'condition' => 'param.darkMode === true', 'params' => ['themeTarget' => 'dark', 'variables' => '{{dark}}']];
$steps[] = ['command' => 'setThemeMode', 'params' => ['enabled' => '{{param.darkMode}}', 'default' => (string) ($config['THEME_DEFAULT'] ?? 'light'), 'userToggle' => '{{param.darkMode}}']];

// 7. The privacy settings a copy may carry, then the generators; the project's own facts go to its deployment.
$deployment = [];
if (is_string($privacy['cookieSection'] ?? null)) $steps[] = ['command' => 'setPrivacyCookieSection', 'params' => ['cookieSection' => $privacy['cookieSection']]];
foreach ((array) ($privacy['hosts'] ?? []) as $host => $h) {
    $params = ['host' => (string) $host, 'kind' => (string) ($h['kind'] ?? '')];
    foreach (['name', 'retention'] as $k) if (isset($h[$k])) $params[$k] = $h[$k];
    if ($params['kind'] === 'self') {
        $deployment[] = ['command' => 'setPrivacyHost', 'params' => $params];
        $params['kind'] = 'third-party'; // on a copy, the operator's own server is someone else's
        unset($params['retention']);
    }
    $steps[] = ['command' => 'setPrivacyHost', 'params' => $params];
}
if (is_array($privacy['operator'] ?? null)) {
    $o = $privacy['operator'];
    $deployment[] = ['command' => 'setPrivacyOperator', 'params' => array_filter(['name' => $o['name'] ?? null, 'kind' => $o['kind'] ?? null,
        'contact' => $o['contact'] ?? null, 'noticeUrl' => $o['noticeUrl'] ?? null], static fn($v) => $v !== null && $v !== '')];
}
if (is_array($privacy['logs'] ?? null)) $deployment[] = ['command' => 'setPrivacyLogs', 'params' => $privacy['logs']];
if (is_string($privacy['authority'] ?? null) && $privacy['authority'] !== '') $deployment[] = ['command' => 'setPrivacyAuthority', 'params' => ['authority' => $privacy['authority']]];
// The cookie page first: the privacy page reads what it finds there.
foreach (['generateCookiePolicy', 'generatePrivacyPolicy'] as $generator) {
    if (isset($generators[$generator])) $steps[] = ['command' => $generator, 'params' => ['route' => $generators[$generator], 'overwrite' => true]];
}
if ($deployment !== [] && isset($generators['generatePrivacyPolicy'])) {
    $deployment[] = ['command' => 'generatePrivacyPolicy', 'params' => ['route' => $generators['generatePrivacyPolicy'], 'overwrite' => true]];
}

// ── The file ─────────────────────────────────────────────────────────────────

/** A value on one line. */
function qs_tfp_line($v): string {
    return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** A value indented as JSON_PRETTY_PRINT writes it, every line after the first moved right by $pad. */
function qs_tfp_indented($v, string $pad): string {
    $text = json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return str_replace("\n", "\n$pad", $text);
}

/**
 * The template as a file a diff reads: its head and every step on a line of their own, every structure on one line under
 * `data` (a page's change is one line), the words indented, the stylesheet and each palette on one line.
 */
function qs_tfp_write(array $t): string {
    $out = "{\n";
    $keys = array_keys($t);
    foreach ($keys as $i => $key) {
        $comma = $i < count($keys) - 1 ? ',' : '';
        $out .= '    ' . qs_tfp_line($key) . ': ';
        if ($key === 'steps') {
            $out .= "[\n";
            foreach ($t['steps'] as $j => $s) $out .= '        ' . qs_tfp_line($s) . ($j < count($t['steps']) - 1 ? ',' : '') . "\n";
            $out .= "    ]$comma\n";
        } elseif ($key === 'data') {
            $out .= "{\n";
            $dk = array_keys($t['data']);
            foreach ($dk as $n => $d) {
                $dcomma = $n < count($dk) - 1 ? ',' : '';
                $value = $t['data'][$d];
                $out .= '        ' . qs_tfp_line($d) . ': ';
                if (in_array($d, ['components', 'pages', 'texts'], true) && is_array($value) && $value !== []) {
                    $out .= "{\n";
                    $ik = array_keys($value);
                    foreach ($ik as $m => $item) {
                        $body = $d === 'texts' ? qs_tfp_indented($value[$item], '            ') : qs_tfp_line($value[$item]);
                        $out .= '            ' . qs_tfp_line((string) $item) . ': ' . $body . ($m < count($ik) - 1 ? ',' : '') . "\n";
                    }
                    $out .= "        }$dcomma\n";
                } else {
                    $out .= qs_tfp_line($value) . "$dcomma\n";
                }
            }
            $out .= "    }$comma\n";
        } else {
            $out .= qs_tfp_line($t[$key]) . "$comma\n";
        }
    }
    return $out . "}\n";
}

// The template's head: the file's own when it has one (each key where it stands), else the project's name and the
// kind general.
$file = "$templatesDir/$templateId.json";
$template = ['id' => $templateId, 'version' => '1.0.0', 'icon' => '🧩',
    'title' => (string) (json_decode((string) @file_get_contents("$project/config/project.json"), true)['name'] ?? $projectId),
    'languages' => [], 'kind' => 'general', 'steps' => [], 'data' => []];
if (is_file($file)) {
    $template = json_decode((string) file_get_contents($file), true);
    if (!is_array($template) || ($template['id'] ?? null) !== $templateId) qs_tool_refuse("$file is not the template $templateId: not replaced");
}
$template['languages'] = $langs;
$template['steps'] = $steps;
$template['data'] = $data;
$text = qs_tfp_write($template);
if (json_decode($text, true) !== $template) {
    fwrite(STDERR, "The file written would not read back as the template: nothing written.\n");
    exit(QS_TOOL_EXIT_LEFT);
}

// The photos: the project's pictures, and those of this template's no longer named.
$records = json_decode((string) @file_get_contents("$photosDir/photos.json"), true)['photos'] ?? [];
$others = array_values(array_diff(array_map(static fn($f) => basename($f, '.json'), glob("$templatesDir/*.json") ?: []), [$templateId]));
$stalePhotos = [];
foreach (glob("$photosDir/$templateId-*") ?: [] as $f) {
    $name = basename($f);
    if (isset($pictures[$name])) continue;
    // Another template's photo is never this one's, though its id may start with this one's.
    if (($records[$name]['template'] ?? $templateId) !== $templateId) continue;
    foreach ($others as $other) if (str_starts_with($name, "$other-") && strlen($other) > strlen($templateId)) continue 2;
    $stalePhotos[] = $f;
}
$unrecorded = array_values(array_filter(array_keys($pictures), static fn($n) => !isset($records[$n])));

$by = [];
foreach ($steps as $s) {
    $k = $s['command'] . (isset($s['params']['type']) && $s['command'] === 'editStructure' ? ' ' . $s['params']['type'] : '');
    $by[$k] = ($by[$k] ?? 0) + 1;
}
$summary = count($steps) . ' steps (' . implode(', ', array_map(static fn($k, $n) => "$k $n", array_keys($by), $by)) . '), '
    . count($pictures) . ' pictures, ' . strlen($text) . ' bytes';

echo "QuickSite — template $templateId from project $projectId" . ($opt['check'] ? ' (check)' : '') . "\n";
if ($opt['check']) {
    $why = [];
    if (str_replace("\r\n", "\n", (string) @file_get_contents($file)) !== $text) $why[] = 'the template is not what the project gives';
    foreach ($pictures as $name => $from) {
        if (!is_file("$photosDir/$name") || hash_file('sha256', "$photosDir/$name") !== hash_file('sha256', $from)) $why[] = "the photo $name is not the project's";
    }
    foreach ($stalePhotos as $f) $why[] = 'the photo ' . basename($f) . ' is no longer the project\'s';
    foreach ($why as $w) echo "  not current  $w\n";
    echo $why === [] ? "  current      $summary\n" : '';
    exit($why === [] ? QS_TOOL_EXIT_OK : QS_TOOL_EXIT_LEFT);
}

if (!is_dir($photosDir)) mkdir($photosDir, 0755, true);
foreach ($pictures as $name => $from) {
    if (!is_file("$photosDir/$name") || hash_file('sha256', "$photosDir/$name") !== hash_file('sha256', $from)) {
        if (!copy($from, "$photosDir/$name")) qs_tool_refuse("The photo $name could not be written");
        echo "  photo        $name\n";
    }
}
foreach ($stalePhotos as $f) {
    @unlink($f);
    echo '  removed      ' . basename($f) . "\n";
}
if (file_put_contents($file, $text) === false) qs_tool_refuse("$file could not be written");
echo "  written      $summary\n";
if ($opt['deployment'] !== null) {
    $list = ['about' => "The settings of project $projectId that the template $templateId leaves out, for that site to run after the template.",
        'steps' => $deployment];
    if (file_put_contents($opt['deployment'], qs_tfp_write($list)) === false) qs_tool_refuse('The deployment list could not be written');
    echo '  deployment   ' . count($deployment) . " steps\n";
}
foreach ($unrecorded as $name) echo "  no record    $name: add it to templates/photos/photos.json\n";
exit($unrecorded === [] ? QS_TOOL_EXIT_OK : QS_TOOL_EXIT_LEFT);
