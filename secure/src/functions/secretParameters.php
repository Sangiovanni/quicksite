<?php
/**
 * The parameters of a command that carry a secret: the one list.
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
