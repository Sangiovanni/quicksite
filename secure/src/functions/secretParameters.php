<?php
/**
 * Where a secret stands in what a command is given: the parameters that carry one, and, in every other command, the
 * names one is typed under. The one home of both.
 *
 * THE PARAMETERS THAT CARRY A SECRET (QS_SECRET_PARAMETERS)
 *
 * A secret is a password, a key, a token, a client secret, or a value that may
 * hold one. It is read from a request's BODY, never from its address: an
 * address is written to the web server's access log, kept in a browser's
 * history and handed on in a Referer, none of which the engine can take back.
 *
 * The list is read in three places, so that none of them keeps a list of its own:
 *
 *   - TrimParametersManagement, the one reader of a command's parameters: a
 *     request that carries a listed parameter in its query string is answered
 *     400 before the command runs, the answer naming the parameter and never
 *     repeating its value.
 *   - LoggingManagement, the command log: a listed parameter is recorded as
 *     sent and never as what it held, whatever is written inside it; so is each
 *     part of the address after the name of a command listed here, where a
 *     secret typed in the wrong place would stand with no name to know it by.
 *   - `help`, which marks the parameter `secret`; the panel's console reads the
 *     mark, draws a text one as a password field and never sends one in an
 *     address.
 *
 * The panel's page carries it as well (layout.php), for the steps of a workflow:
 * js/core/workflow-runner.js keeps none of them in the browser and draws none.
 *
 * A NEW COMMAND THAT TAKES A SECRET lists it here, takes it by POST, since a GET
 * has no body to carry it, and reads nothing from the address after its name.
 * What is about a person alone (a password, a setup key) is no command's: the
 * account door reads a POST's fields from its body alone (accountDoor.php),
 * whatever their names.
 *
 * `setApiKey`: `key` is the API key itself.
 *
 * `testApiEndpoint`: `authToken` is the credential of the test; `headers` may
 * carry an API key as an extra header; `testData` is the body of the test call,
 * which holds a password when a sign-in endpoint is tested. Its `queryParams`
 * and `pathParams` are not listed: they are written into the tested address by
 * the author's own choice.
 *
 * THE NAMES A SECRET IS TYPED UNDER (QS_SECRET_NAMES)
 *
 * A key can be typed in a command that takes none: in an API's `auth`, in a
 * header of an endpoint, in the query of an address. There the only sign of it is
 * the name it stands under. Two readers go by these names, at any depth: the
 * command log, which replaces whatever stands under one, and the workflow runner,
 * which neither keeps nor draws it and has it typed again. A word hidden for
 * nothing costs nothing in a log; in a run it asks a person for something they
 * never typed. So the runner has two lists more: what is CONTENT, where the names
 * are the author's own and nothing is looked for (QS_CONTENT_PLACES), and the
 * parameters that hold an address, whose query and whose part before the server
 * are read (QS_LOG_ADDRESS_PARAMETERS). Everything else is looked into, a command
 * added tomorrow included.
 *
 * Dependency-free: needs nothing of init.php, so the reader can require it
 * before a command is known to exist.
 */

if (!defined('QS_SECRET_PARAMETERS')) {
    /** Command => the names of its parameters that carry a secret. */
    define('QS_SECRET_PARAMETERS', [
        'setApiKey'           => ['key'],
        'setOAuthCredentials' => ['client_secret'],
        'testApiEndpoint'     => ['authToken', 'headers', 'testData'],
    ]);
}

if (!defined('QS_SECRET_COMMAND_PLAIN')) {
    /**
     * The same commands => their other parameters, all that `help` names and does not mark: what of such a command may be
     * kept or shown. Whatever a step of one holds beside these two lists is read as a secret in the wrong place
     * (js/core/workflow-runner.js), so a parameter `help` gains goes in one of them.
     */
    define('QS_SECRET_COMMAND_PLAIN', [
        'setApiKey'           => ['apiId', 'set', 'origin', 'clear'],
        'setOAuthCredentials' => ['provider', 'set', 'client_id', 'clear'],
        'testApiEndpoint'     => ['endpointId', 'apiId', 'queryParams', 'pathParams', 'origin', 'timeout'],
    ]);
}

if (!defined('QS_SECRET_NAMES')) {
    /**
     * The names a secret stands under, as a pattern with no delimiter, read without regard to case by PHP and by the
     * panel's scripts: written with what the two read alike, and nothing else (no lookbehind, which an older browser refuses).
     *
     * Deliberate boundary choices, verified against the live command surface:
     *   \bkey\b     matches a bare `key` but NOT the translation commands' `keys`
     *               (setTranslationKeys / deleteTranslationKeys), whose body IS the
     *               content being audited.
     *   \bauth\b    matches an API's `auth` block but NOT `author`.
     *   api[_-]?key catches apiKey / api_key / api-key, which \bkey\b cannot see
     *               (no word boundary inside "apiKey").
     *   sess(ion)?[_-]?id, (^|[^a-z])session(?![a-z]), \bsid\b
     *               a session's id is the credential a cookie carries, under
     *               whatever name the user interface gives its cookie: session_id,
     *               sessionId, a bare `session` or `sid`, and a cookie's own name
     *               (qs_session, PHPSESSID); NOT a word that merely holds the
     *               letters (`possession`).
     *   \bcookie\b  a Cookie or Set-Cookie header copied into a body, but NOT the
     *               consent commands' `cookieSection` and `cookieMode`, which are
     *               settings of a site and the content being audited.
     */
    define('QS_SECRET_NAMES',
        'pass|secret|token|credential|\bkey\b|api[_-]?key|private[_-]?key|\bauth\b|authoriz|signature|\bsalt\b|sess(ion)?[_-]?id|(^|[^a-z])session(?![a-z])|\bsid\b|\bcookie\b');
}

if (!defined('QS_LOG_ADDRESS_PARAMETERS')) {
    /**
     * The parameters a person types an address in, per command. An address can carry a name and a password before its
     * server, and a key in its query or its fragment, where no field's name shows them. The command log keeps of each its
     * scheme, its server with its port, and its path alone (qs_log_address()), in the body and in the query string alike:
     * whoever reads the project's History would read the rest. The workflow runner keeps an address whole, or, when it
     * carries one of those, not at all.
     *
     * A NEW COMMAND THAT TAKES AN ADDRESS a person types lists the parameter here.
     */
    define('QS_LOG_ADDRESS_PARAMETERS', [
        'uploadAsset'        => ['url'],
        'addApi'             => ['baseUrl'],
        'editApi'            => ['baseUrl'],
        'getSiteMap'         => ['baseUrl'],
        'setSiteMapConfig'   => ['baseUrl', 'customUrls'],
        'setPrivacyHost'     => ['host', 'privacyUrl'],
        'setPrivacyOperator' => ['noticeUrl'],
        'setApiKey'          => ['origin'],
        'testApiEndpoint'    => ['origin'],
    ]);
}

if (!defined('QS_CONTENT_PLACES')) {
    /**
     * What of a command is CONTENT: the words of a site, a structure, a stylesheet, a component's data, a snippet. The names
     * in it are the author's own (a page called `secret`, a field called `password`), and what is written there goes on a
     * page anybody reads: the workflow runner looks for no secret in it.
     *
     * Command => the places of its content: a parameter's name, or the names that lead to it with a dot between two, a
     * list's numbers left out (`resolver.expose`); a star and a dot before a name, wherever it stands in the command.
     *
     * A PARAMETER THAT HOLDS CONTENT JOINS THIS LIST. One left out is looked into: a run stopped before its end then asks
     * for whatever stood under a name of QS_SECRET_NAMES, or for an address with one in its query.
     */
    define('QS_CONTENT_PLACES', [
        // Structures, and the attributes of an element.
        'editStructure'       => ['structure'],
        'addNode'             => ['params', 'textValue'],
        'editNode'            => ['addParams'],
        'addComplexElement'   => ['config'],
        'createSnippet'       => ['structure', 'translations', 'description'],
        // A component's data, and the attributes of its call.
        'addComponentToNode'  => ['data', 'params'],
        'editComponentToNode' => ['data'],
        // The words of the site, and what is said of a page or a picture.
        'setTranslationKeys'  => ['translations'],
        'importStructureTranslations' => ['header', 'rows'],
        'editTitle'           => ['title'],
        'setSocialPreview'    => ['description'],
        'uploadAsset'         => ['alt', 'description'],
        'editAsset'           => ['alt', 'description'],
        // The stylesheet, a rule's selector being a part of it.
        'editStyles'          => ['content', 'css'],
        'setRootVariables'    => ['variables'],
        'setStyleRule'        => ['selector', 'styles'],
        'deleteStyleRule'     => ['selector'],
        'setKeyframes'        => ['frames'],
        // What a page does in the browser: a verb's arguments, a page's state, the names a page reads an answer by.
        'addInteraction'      => ['params'],
        'editInteraction'     => ['params'],
        'addPageEvent'        => ['params'],
        'editPageEvent'       => ['params'],
        'setStateStores'      => ['stores'],
        'setRouteResolver'    => ['resolver.expose'],
        // What an endpoint declares of a call and of its answer, field by field (a sign-in's schema has a `password`), and
        // where its answer is written in a page. Its headers, its address and its `auth` are looked into.
        'addApi'              => ['*.requestSchema', '*.responseSchema', '*.responseBindings'],
        'editApi'             => ['*.requestSchema', '*.responseSchema', '*.responseBindings'],
    ]);
}

if (!function_exists('qs_secret_parameters')) {
    /**
     * The names of a command's parameters that carry a secret; none for a command the list does not name.
     *
     * @return list<string>
     */
    function qs_secret_parameters(string $command): array
    {
        return QS_SECRET_PARAMETERS[$command] ?? [];
    }
}

if (!function_exists('qs_secret_parameter_in_query')) {
    /**
     * The first secret parameter of a command that a query string carries, or null.
     *
     * Asked with the query string as PHP parsed it ($_GET): a parameter is there
     * when its name is a top-level key, whatever it holds, an empty value and a
     * nested one (`name[x]=…`) included. PHP has already folded the spellings it
     * reads as the same name, so the name the command would read is the name
     * tested here.
     *
     * @param array<array-key, mixed> $query
     */
    function qs_secret_parameter_in_query(string $command, array $query): ?string
    {
        foreach (qs_secret_parameters($command) as $name) {
            if (array_key_exists($name, $query)) {
                return $name;
            }
        }
        return null;
    }
}
