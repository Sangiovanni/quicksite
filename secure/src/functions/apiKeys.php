<?php
/**
 * apiKeys.php — the keys a project's APIs ask for: where they are kept, and the one place that decides
 * whether a key leaves with a call.
 *
 * A KEY BELONGS TO A PROJECT, TO ONE OF ITS APIS, TO ONE USE AND TO ONE SERVER. Somebody who may set the
 * project's API keys types it on the APIs page (`setApiKey`), and it is kept in the project's
 * `data/api-keys.json`, two sets an API (projectKeyFiles.php): `preview`, which the project's pages use on
 * this installation, and `build`, which a build carries to the deployed site when it was asked to. Each is
 * kept with the ORIGIN it was saved for: the scheme, the name and the port of the API's address that day.
 * No command answers a key, only whether one is saved and for which server.
 *
 *     { "catalogue": { "preview": { "origin": "https://api.example.com", "key": "…" }, "build": { … } } }
 *
 * IT IS SENT ONLY TO THE SERVER IT WAS SAVED FOR. qs_api_key_for() is asked with the finished address of
 * the call, once the path and the values are in it, and never with the registry's base address alone: a
 * path can carry on the name of the host. Whatever changed since the key was saved — the API's address, by
 * a command, a restore, an import or a hand; an endpoint's own authentication — the address the call goes
 * to is read again, strictly (qs_url_origin()), and another origin gets no key and no call.
 *
 * A BUILT SITE carries this file and, for each API its pages call with a key, the `build` set at
 * `<secure>/data/api-keys.json`: the origin always, the key only when the build was asked to include it,
 * else words that say where to put it (qs_api_build_keys()). There the server's own variable,
 * QS_API_<API>_KEY, comes first. It names its server as the file does, the address then the key
 * (qs_api_variable_key()), so a site built again for another address, or another site of the same server,
 * is not sent it. The installation never reads such a variable: it would serve every project.
 *
 * This file travels into every build, so it requires only files a build carries.
 */

require_once __DIR__ . '/environment.php';     // qs_is_development
require_once __DIR__ . '/projectKeyFiles.php'; // the project's key files

/** The project's file of API keys, a name of QS_PROJECT_KEY_FILES. */
const QS_API_KEY_FILE = 'api-keys.json';

/** The longest key a project may store, in bytes. */
const QS_API_KEY_MAX = 4096;

/** From how many characters a key an answer repeats is masked: a shorter one is found in ordinary text. */
const QS_API_KEY_MASK_FROM = 8;

/**
 * The origin of an address: its scheme, its name and its port, in lower case, the scheme's own port left
 * out. Null for whatever is not plainly `http` or `https`, `://`, one name (or an address in brackets), a
 * port or none, then the path, the query, the fragment or the end.
 *
 * Strict on purpose. Readers of addresses do not all agree on one that is badly formed, and the origin
 * decides where a key goes: a name before the host, a backslash, a space, a control character, a letter
 * outside ASCII or a dot at the name's end have no origin here, and what has no origin is sent no key.
 */
function qs_url_origin(string $url): ?string
{
    if (preg_match('/[\x00-\x20\x7F-\xFF\\\\]/', $url) === 1
        || preg_match('~^(https?)://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:.]+\])(?::([0-9]{1,5}))?(?=[/?#]|$)~iD', $url, $m) !== 1) {
        return null;
    }
    $scheme = strtolower($m[1]);
    $port = isset($m[3]) ? (int) $m[3] : null;
    if ($port !== null && ($port < 1 || $port > 65535)) {
        return null;
    }
    $own = $scheme === 'https' ? 443 : 80;
    return $scheme . '://' . strtolower($m[2]) . ($port === null || $port === $own ? '' : ':' . $port);
}

/**
 * Why no key may be saved for an origin, nor sent to it: 'address_unreadable' when there is none
 * (qs_url_origin()), 'address_not_https' for a plain http one, where whoever is on the way reads the key;
 * null when a key may go there. Plain http is accepted in development alone, the switch that lets the
 * server reach an address of the local network, as for the OAuth providers' addresses.
 */
function qs_api_key_origin_problem(?string $origin): ?string
{
    if ($origin === null) {
        return 'address_unreadable';
    }
    return strncmp($origin, 'https://', 8) === 0 || qs_is_development() ? null : 'address_not_https';
}

/**
 * True for a key a project may store, and a call may send: 1 to QS_API_KEY_MAX printable ASCII characters,
 * a space inside but not at an end (some APIs want a word before the key), and not the words that stand
 * for a key left out.
 */
function qs_api_key_value_ok(#[\SensitiveParameter] string $key): bool
{
    return strlen($key) <= QS_API_KEY_MAX
        && preg_match('/^[\x21-\x7E](?:[\x20-\x7E]*[\x21-\x7E])?$/D', $key) === 1
        && !qs_is_key_placeholder($key);
}

/** An API's id as a sentence names it, in a log line or an answer: a registry can arrive by import or by hand. */
function qs_api_key_label(string $apiId): string
{
    return substr((string) preg_replace('/[^A-Za-z0-9_-]/', '?', $apiId), 0, 64);
}

/** The server's variable that holds an API's key on a deployed site: `catalogue` reads QS_API_CATALOGUE_KEY. */
function qs_api_key_variable(string $apiId): string
{
    return qs_server_variable('QS_API_', $apiId) . '_KEY';
}

/**
 * The variable of each API of a list, id => its name, or null for ids that give one name (`my-api` and
 * `my_api`): it could not say whose key it holds, so none of them is read from it.
 *
 * @param list<int|string> $apiIds the APIs of one site's key file
 * @return array<int|string, ?string>
 */
function qs_api_key_variables(array $apiIds): array
{
    $names = array_combine($apiIds, array_map(static fn ($id): string => qs_api_key_variable((string) $id), $apiIds));
    $times = array_count_values($names);
    return array_map(static fn (string $name): ?string => $times[$name] === 1 ? $name : null, $names);
}

/**
 * What the server's variable of an API holds: the origin it is for and the key, or null when it is not
 * written so. Its form is an address, a space, then the key: `https://api.example.com the-key`.
 *
 * @return array{origin: string, key: string}|null
 */
function qs_api_variable_key(#[\SensitiveParameter] string $value): ?array
{
    $parts = explode(' ', $value, 2);
    $origin = qs_url_origin($parts[0]);
    return $origin !== null && qs_api_key_value_ok($parts[1] ?? '') ? ['origin' => $origin, 'key' => $parts[1]] : null;
}

/**
 * The line that gives an API's key by the server's variable, ready to copy, for each server a build is made
 * for. The address and the key are one value, so it stands in quotes; `the-key` is the one word to replace.
 *
 * @return array<string, string> the server => its line
 */
function qs_api_variable_lines(string $variable, string $origin): array
{
    return ['Apache' => "SetEnv $variable '$origin the-key'", 'nginx' => "fastcgi_param $variable '$origin the-key';"];
}

/** Those lines after the words that stand for a key left out (qs_key_placeholder()). */
function qs_api_variable_how(string $variable, string $origin): string
{
    $lines = qs_api_variable_lines($variable, $origin);
    return ". Apache: {$lines['Apache']}   nginx: {$lines['nginx']}";
}

/**
 * The project's keys, API => set => {origin, key}, the well-formed sets alone: an origin written as
 * qs_url_origin() writes it, and a key. A set with its origin and no key a call can send — the words a
 * build writes for one it left out, a paste gone wrong — answers key null, and is never sent.
 *
 * @param string|null $why OUT, with null: why (qs_project_key_file_read())
 * @return array<string, array<string, array{origin: string, key: ?string}>>|null null when the file cannot
 *         be read, or is no JSON object
 */
function qs_api_keys_read(?string &$why = null): ?array
{
    $data = qs_project_key_file_read(QS_API_KEY_FILE, $why);
    return $data === null ? null : qs_api_keys_well_formed($data);
}

/** The well-formed sets of a key file's content: what qs_api_keys_read() answers. */
function qs_api_keys_well_formed(#[\SensitiveParameter] array $data): array
{
    $out = [];
    foreach ($data as $apiId => $sets) {
        foreach (is_array($sets) ? QS_PROJECT_KEY_SETS : [] as $set) {
            $origin = $sets[$set]['origin'] ?? null;
            $key = $sets[$set]['key'] ?? null;
            if (is_string($origin) && qs_url_origin($origin) === $origin) {
                $out[$apiId][$set] = ['origin' => $origin, 'key' => is_string($key) && qs_api_key_value_ok($key) ? $key : null];
            }
        }
    }
    return $out;
}

/**
 * Change the project's API keys, by the one change of a key file (qs_project_key_file_change(), whose answer this
 * gives). A set with no key is not written.
 *
 * @param callable(array): ?array $change is handed the sets qs_api_keys_read() answers, and answers what
 *                                        they become, or null to leave the file as it is
 */
function qs_api_keys_change(callable $change): string
{
    return qs_project_key_file_change(QS_API_KEY_FILE, static function (#[\SensitiveParameter] array $held) use ($change): ?array {
        $keys = $change(qs_api_keys_well_formed($held));
        if ($keys === null) {
            return null;
        }
        $stored = [];
        foreach ($keys as $apiId => $sets) {
            foreach ($sets as $set => $value) {
                if ($value['key'] !== null) {
                    $stored[$apiId][$set] = ['origin' => $value['origin'], 'key' => $value['key']];
                }
            }
        }
        return $stored;
    });
}

/**
 * Forget the keys the project holds for an API, those of $sets, by the one change of a key file. Answers what
 * qs_project_key_file_change() does; $gone names the sets that were there. What stands under the API's id
 * goes whatever its shape, one written by hand and never read included; no other API's entry is touched.
 *
 * @param list<string>      $sets
 * @param list<string>|null $gone OUT
 */
function qs_api_key_forget(string $apiId, array $sets = QS_PROJECT_KEY_SETS, ?array &$gone = null): string
{
    $gone = [];
    return qs_project_key_file_change(QS_API_KEY_FILE, static function (#[\SensitiveParameter] array $held) use ($apiId, $sets, &$gone): ?array {
        if (!array_key_exists($apiId, $held)) {
            return null;
        }
        $mine = is_array($held[$apiId]) ? $held[$apiId] : [];
        $gone = array_values(array_intersect($sets, array_keys($mine)));
        if ($mine !== [] && $gone === []) {
            return null;
        }
        $held[$apiId] = array_diff_key($mine, array_flip($gone));
        if ($held[$apiId] === []) {
            unset($held[$apiId]);
        }
        return $held;
    });
}

/**
 * THE key a call to $url carries for an API, or why it carries none: asked by every call that sends one
 * (serverFetch.php, testApiEndpoint), with the finished address.
 *
 *   installation  the project's `preview` key;
 *   built site    the server's QS_API_<API>_KEY when it is set for this server, else the `build` key the
 *                 build carries. Two APIs of the site whose ids give one variable's name are read from no
 *                 variable.
 *
 * Whichever it is, the origin of $url must be the one it was saved for, and the one the file names. The
 * caller sends nothing when this answers no key.
 *
 * @return array{key: string}|array{key: null, code: string, error: string, origin: ?string, saved_for: ?string}
 *         `code` is 'missing', 'left_out', 'other_origin', 'address_not_https', 'address_unreadable' or
 *         'unreadable'; `error` the sentence for the person who can mend it
 */
function qs_api_key_for(string $apiId, string $url): array
{
    $api = qs_api_key_label($apiId);
    $origin = qs_url_origin($url);
    $no = static fn (string $code, string $error, ?string $savedFor = null): array =>
        ['key' => null, 'code' => $code, 'error' => $error, 'origin' => $origin, 'saved_for' => $savedFor];

    $problem = qs_api_key_origin_problem($origin);
    if ($problem === 'address_unreadable') {
        return $no($problem, "The address the API '$api' is called at does not name one server plainly, so its key is not sent.");
    }
    if ($problem !== null) {
        return $no($problem, "The API '$api' is called at $origin, which is not https: its key would travel in clear, so it is not sent.");
    }

    $file = qs_project_key_file_label(QS_API_KEY_FILE);
    $keys = qs_api_keys_read($why);
    if ($keys === null) {
        return $no('unreadable', qs_project_key_file_problem(QS_API_KEY_FILE, (string) $why) . ", so the key of the API '$api' cannot be read.");
    }

    $installation = qs_on_installation();
    $held = $keys[$apiId][$installation ? 'preview' : 'build'] ?? null;
    if ($held === null) {
        return $no('missing', $installation
            ? "This project has no preview key for the API '$api'. Someone who may set the project's API keys saves it on the APIs page."
            : "This site holds nothing for the API '$api' in $file, so it does not know which server its key is for. Build the site again.");
    }
    if ($held['origin'] !== $origin) {
        return $no('other_origin', "The key of the API '$api' was saved for {$held['origin']}, so it is not sent to $origin."
            . ($installation ? ' Save it again for this address.' : ''), $held['origin']);
    }

    $key = $held['key'];
    $variable = $installation ? null : qs_api_key_variables(array_keys($keys))[$apiId];
    $value = $variable === null ? null : qs_server_value($variable);
    if ($value !== null) {
        $set = qs_api_variable_key($value);
        if ($set === null) {
            return $no('unreadable', "$variable is set on this server, and is not written '$origin the-key': the address its key is for, a space, then a key a call can send.");
        }
        // One set for another server is another site's, or this one's before its API moved.
        if ($set['origin'] === $origin) {
            $key = $set['key'];
        } elseif ($key === null) {
            return $no('other_origin', "$variable is set on this server for another address, so its key is not sent to $origin. For this API it is written '$origin the-key'.");
        }
    }
    if ($key === null) {
        return $no('left_out', $installation
            ? "This project has no preview key for the API '$api'. Someone who may set the project's API keys saves it on the APIs page."
            : "The key of the API '$api' is not in this site: write it into $file" . ($variable === null ? '.' : ", or set $variable on the server to '$origin the-key'."));
    }
    return ['key' => $key];
}

/**
 * The APIs the project's pages call with a key on the server: each API a page's data resolver reads through
 * an endpoint whose authentication is an API key. id => the API, as the registry holds it. What a build
 * needs a key for: a key no page uses stays in the project, one that only a resolver left for a route the
 * project does not have would read included. Asked on the installation alone.
 *
 * @return array<int|string, array>
 */
function qs_api_keyed_by_pages(): array
{
    require_once __DIR__ . '/apiRegistry.php';
    require_once __DIR__ . '/resolverRegistry.php';
    require_once __DIR__ . '/utilsManagement.php'; // qs_project_pages
    $pages = qs_project_pages();
    $out = [];
    foreach (qs_resolvers_load_sidecar() as $route => $entry) {
        foreach (in_array((string) $route, $pages, true) ? qs_resolver_normalize_entry($entry) : [] as $config) {
            $endpoint = ($config['kind'] ?? 'data') === 'data' && is_string($config['endpoint'] ?? null)
                ? qs_api_endpoint_named($config['endpoint']) : null;
            $api = $endpoint === null ? null : qs_api_get((string) $endpoint['apiId']);
            if ($api !== null && qs_api_effective_callable_from($api, $endpoint) !== 'client'
                && (qs_api_effective_auth($api['auth'] ?? null, $endpoint['auth'] ?? null)['type'] ?? null) === 'apiKey') {
                $out[$endpoint['apiId']] = $api;
            }
        }
    }
    return $out;
}

/**
 * What a build carries of the project's API keys: its key file's content, `build` sets alone, and what its
 * author is told of them.
 *
 * Every API the pages call with a key (qs_api_keyed_by_pages()) has its entry, with the origin the deployed
 * site holds the key to, and the key only when $withKeys: else, or when none is saved for that address,
 * words that say where to put it. So the person who deploys has one place to write it, whatever was saved.
 *
 * `report` names the APIs, each by its id: `apis`, all of them; `missing`, no build key is saved;
 * `other_address`, the one saved is for another server than the API's; `left_out`, one is saved and was not
 * asked for; `unsendable`, the address is not https, or names no server plainly, so the deployed site sends
 * no key to it, in production. An API no key can be saved for here (qs_api_key_origin_problem()) is told as
 * that alone, and its key, one saved while the installation was in development, stays home.
 *
 * @return array{keys: array, variables: array<int|string, ?string>, carries: bool, report: array<string, list<string>>}
 */
function qs_api_build_keys(bool $withKeys): array
{
    $saved = qs_api_keys_read() ?? [];
    $apis = qs_api_keyed_by_pages();
    $variables = qs_api_key_variables(array_keys($apis));
    $keys = [];
    $carries = false;
    $report = ['apis' => array_map('strval', array_keys($apis)), 'missing' => [], 'other_address' => [], 'left_out' => [], 'unsendable' => []];
    foreach ($apis as $apiId => $api) {
        $origin = qs_api_own_origin($api);
        if ($origin === null || strncmp($origin, 'https://', 8) !== 0) {
            $report['unsendable'][] = (string) $apiId;
        }
        if ($origin === null) {
            continue;
        }
        $held = $saved[$apiId]['build'] ?? null;
        $why = null;
        if ($held === null || $held['key'] === null) {
            $why = 'missing';
        } elseif ($held['origin'] !== $origin) {
            $why = 'other_address';
        } elseif (!$withKeys) {
            $why = 'left_out';
        }
        $sendable = qs_api_key_origin_problem($origin) === null;
        if ($sendable && $why !== null) {
            $report[$why][] = (string) $apiId;
        }
        $carried = $sendable && $why === null;
        $carries = $carries || $carried;
        $keys[$apiId] = ['build' => ['origin' => $origin,
            'key' => $carried ? $held['key'] : qs_key_placeholder('the key of this API', $variables[$apiId],
                $variables[$apiId] === null ? '' : qs_api_variable_how($variables[$apiId], $origin))]];
    }
    return ['keys' => $keys, 'variables' => $variables, 'carries' => $carries, 'report' => $report];
}

/**
 * What the lists and the APIs page say of an API's keys, and never a key: whether a call to it carries one,
 * the server a key saved now would be for (null, and why, when none can be saved), and each set: whether a
 * key is saved, for which server, and whether calls carry it today.
 *
 * @param ?array       $keys what qs_api_keys_read() answers: with null, `saved` and `sent` are null too, not known
 * @param list<string> $sets the sets to tell of: what qs_caller_api_key_sets() answers
 */
function qs_api_keys_state(string $apiId, array $api, #[\SensitiveParameter] ?array $keys, array $sets): array
{
    require_once __DIR__ . '/apiRegistry.php'; // qs_api_takes_key
    $origin = qs_api_own_origin($api);
    $why = qs_api_key_origin_problem($origin);
    $state = ['needed' => qs_api_takes_key($api), 'origin' => $why === null ? $origin : null, 'why' => $why];
    foreach ($sets as $set) {
        $held = $keys[$apiId][$set] ?? null;
        $saved = $held !== null && $held['key'] !== null;
        $state[$set] = $keys === null ? ['saved' => null, 'origin' => null, 'sent' => null] : [
            'saved'  => $saved,
            'origin' => $saved ? $held['origin'] : null,
            'sent'   => $saved && $state['needed'] && $why === null && $held['origin'] === $origin,
        ];
    }
    return $state;
}

/** The origin of an API's own address: the server a key saved for it now is for. */
function qs_api_own_origin(array $api): ?string
{
    return is_string($api['baseUrl'] ?? null) ? qs_url_origin($api['baseUrl']) : null;
}

/**
 * An answer with the key it repeats masked, wherever it stands in it: some servers send back the headers
 * they received. Text, or what was decoded from an answer. The key, and each word of a key of several
 * words, from QS_API_KEY_MASK_FROM characters, as they are and as JSON, HTML and an address spell them.
 *
 * It is no wall: a server that is given a key can always tell it in another form.
 */
function qs_api_key_masked(#[\SensitiveParameter] mixed $answer, #[\SensitiveParameter] string $key): mixed
{
    $parts = array_values(array_unique(array_filter([$key, ...explode(' ', $key)],
        static fn (#[\SensitiveParameter] string $part): bool => strlen($part) >= QS_API_KEY_MASK_FROM)));
    if ($parts === []) {
        return $answer;
    }
    $spelled = [];
    foreach ($parts as $part) {
        array_push($spelled, $part, substr((string) json_encode($part), 1, -1), substr((string) json_encode($part, JSON_UNESCAPED_SLASHES), 1, -1),
            htmlspecialchars($part, ENT_QUOTES | ENT_HTML5), htmlspecialchars($part), rawurlencode($part), urlencode($part));
    }
    $spelled = array_values(array_unique($spelled));
    usort($spelled, static fn (#[\SensitiveParameter] string $a, #[\SensitiveParameter] string $b): int => strlen($b) <=> strlen($a));
    $mask = static function (#[\SensitiveParameter] mixed $value) use (&$mask, $parts, $spelled): mixed {
        if (is_string($value)) {
            return str_replace($spelled, '***', $value);
        }
        if (is_int($value) || is_float($value)) {
            return in_array((string) $value, $parts, true) ? '***' : $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $name => $inner) {
            $out[is_string($name) || in_array((string) $name, $parts, true) ? str_replace($spelled, '***', (string) $name) : $name] = $mask($inner);
        }
        return $out;
    };
    return $mask($answer);
}
