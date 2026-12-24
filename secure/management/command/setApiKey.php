<?php
/**
 * setApiKey — save or remove one of the two keys this project holds for an API
 *
 * @method POST
 * @url /management/p/<projectId>/setApiKey
 * @auth required
 * @permission api.keys
 *
 * Body (JSON):
 *   {
 *     "apiId":  "catalogue",                 // Required — an API of the project's registry
 *     "set":    "preview",                   // Required — "preview" (the project's pages on this
 *                                            //   installation) or "build" (carried by a build)
 *     "key":    "...",                       // Required unless "clear"
 *     "origin": "https://api.example.com",   // Optional — the address the key is believed to be for:
 *                                            //   refused when the API's is another
 *     "clear":  false                        // Optional — true removes this key
 *   }
 *
 * Writes the project's own data/api-keys.json and nothing else (apiKeys.php). A key is saved with the
 * origin of the API's address, and goes to that server alone, whatever the registry says later. No answer
 * holds a key: a key saved cannot be read back, which is why `origin` is offered — between the moment a
 * person reads the address and the moment they save, somebody may have changed it.
 *
 * `key` is one of the engine's secret parameters (secretParameters.php): it is read from the body alone, a
 * request that carries it in its address is refused before this command runs, and the command log never
 * records it.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php'; // qs_param_string
require_once SECURE_FOLDER_PATH . '/src/functions/apiRegistry.php';
require_once SECURE_FOLDER_PATH . '/src/functions/apiKeys.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php';           // qs_small_write_refused, read by the shared refusal
require_once SECURE_FOLDER_PATH . '/src/functions/resolverCache.php';

function __command_setApiKey(#[\SensitiveParameter] array $params = [], array $urlParams = []): ApiResponse {
    $apiId = qs_param_string($params, 'apiId');
    $set   = qs_param_string($params, 'set');
    $clear = filter_var($params['clear'] ?? false, FILTER_VALIDATE_BOOLEAN);

    $errors = [];
    if ($apiId === null || $apiId === '') {
        $errors[] = ['field' => 'apiId', 'reason' => 'required'];
    }
    if ($set === null || !in_array($set, QS_PROJECT_KEY_SETS, true)) {
        $errors[] = ['field' => 'set', 'reason' => 'invalid_value', 'expected' => "'preview' or 'build'"];
    }
    if ($errors !== []) {
        return __setApiKey_invalid($errors);
    }

    $api = qs_api_get($apiId);
    $noApi = ApiResponse::create(404, 'api.error.not_found')
        ->withMessage("This project has no API '" . qs_api_key_label($apiId) . "'. listApiEndpoints lists its APIs.");

    if ($clear) {
        // Always taken: a key no call sends, or one an API that is gone left behind, is only a risk.
        $why = qs_api_key_forget($apiId, [$set], $gone);
        if ($why !== '') {
            return qs_project_key_file_refusal(QS_API_KEY_FILE, $why);
        }
        if ($gone === [] && !is_array($api)) {
            return $noApi;
        }
        return ApiResponse::create(200, 'api.key.cleared')
            ->withMessage("The $set key of '" . qs_api_key_label($apiId) . "' was removed")
            ->withData(['apiId' => $apiId, 'set' => $set, 'origin' => null, 'key_set' => false,
                'resolverCacheCleared' => __setApiKey_forgetAnswers($apiId, $set)]);
    }
    if (!is_array($api)) {
        return $noApi;
    }

    $key = qs_param_string($params, 'key');
    if ($key === null || $key === '') {
        $errors[] = ['field' => 'key', 'reason' => 'required'];
    } elseif (!qs_api_key_value_ok($key)) {
        $errors[] = ['field' => 'key', 'reason' => 'invalid_format',
            'hint' => 'At most ' . QS_API_KEY_MAX . ' printable ASCII characters, with no space at an end.'];
    }
    $believed = $params['origin'] ?? null;
    if ($believed !== null && (!is_string($believed) || qs_url_origin($believed) === null)) {
        $errors[] = ['field' => 'origin', 'reason' => 'invalid_format', 'hint' => 'An address, http or https, as https://api.example.com.'];
    }
    $origin = qs_api_own_origin($api);
    if (!qs_api_takes_key($api)) {
        $errors[] = ['field' => 'apiId', 'reason' => 'takes_no_key',
            'hint' => 'No call to this API carries a key: set its authentication to an API key first.'];
    } elseif (($problem = qs_api_key_origin_problem($origin)) !== null) {
        $errors[] = ['field' => 'apiId', 'reason' => $problem, 'hint' => $problem === 'address_not_https'
            ? "This API's address is not https: a key would travel in clear, so none is saved for it."
            : "This API's address does not name one server plainly, so no key is saved for it."];
    }
    if ($errors !== []) {
        return __setApiKey_invalid($errors);
    }

    if ($believed !== null && qs_url_origin($believed) !== $origin) {
        return ApiResponse::create(409, 'api.key.address_changed')
            ->withMessage("The address of '" . qs_api_key_label($apiId) . "' is now $origin, not " . qs_url_origin($believed)
                . '. Nothing was saved. Save the key again if it is for this address.')
            ->withData(['apiId' => $apiId, 'set' => $set, 'origin' => $origin, 'sent' => qs_url_origin($believed)]);
    }

    $why = qs_api_keys_change(static function (#[\SensitiveParameter] array $keys) use ($apiId, $set, $origin, $key): array {
        $keys[$apiId][$set] = ['origin' => $origin, 'key' => $key];
        return $keys;
    });
    if ($why !== '') {
        return qs_project_key_file_refusal(QS_API_KEY_FILE, $why);
    }
    return ApiResponse::create(200, 'api.key.saved')
        ->withMessage("The $set key of '" . qs_api_key_label($apiId) . "' was saved. It is sent to $origin alone.")
        ->withData(['apiId' => $apiId, 'set' => $set, 'origin' => $origin, 'key_set' => true,
            'resolverCacheCleared' => __setApiKey_forgetAnswers($apiId, $set)]);
}

/** The refusal of a malformed request: $errors names each field and why. */
function __setApiKey_invalid(array $errors): ApiResponse {
    return ApiResponse::create(400, 'validation.failed')
        ->withMessage($errors[0]['hint'] ?? 'Invalid API key request')
        ->withErrors($errors);
}

/** The API's kept answers came with the key its pages used until now: they go when the preview key changes. */
function __setApiKey_forgetAnswers(string $apiId, string $set): int {
    return $set === 'preview' ? clearResolverCacheForApi($apiId) : 0;
}

if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_setApiKey($trimParams->params(), $trimParams->additionalParams())->send();
}
