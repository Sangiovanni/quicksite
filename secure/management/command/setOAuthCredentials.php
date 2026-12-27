<?php
/**
 * setOAuthCredentials — set or clear one of this project's key sets for an OAuth provider
 *
 * @method POST
 * @url /management/p/<projectId>/setOAuthCredentials
 * @auth required
 * @permission oauth.manage
 *
 * Body (JSON):
 *   {
 *     "provider":      "google",     // Required — a provider the installation offers
 *     "set":           "preview",    // Required — "preview" (sign-in on this installation)
 *                                    //   or "build" (carried by a build to the deployed site)
 *     "client_id":     "...",        // Required unless "clear"
 *     "client_secret": "...",        // Required the first time; omitted later = keep the stored one
 *     "clear":         false         // Optional — true removes this set
 *   }
 *
 * Writes the project's own data/oauth-secrets.json and nothing else: the providers belong to the
 * installation (a file its operator edits, which no command writes), the keys to the project. The file is
 * read, changed and written while the project is held (qs_oauth_keys_change()), so two people who save at once lose
 * nothing. The answer never contains the secret, only whether one is stored.
 *
 * The secret must come in the request body: a value in the address would be written to the web
 * server's access log. `client_secret` is one of the engine's secret parameters
 * (secretParameters.php): a request that carries it in its address is refused where every
 * command's parameters are read, before this command runs.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';      // qs_param_string
require_once SECURE_FOLDER_PATH . '/src/functions/oauthProviderHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refused, read by the shared refusal

function __command_setOAuthCredentials(#[\SensitiveParameter] array $params = [], array $urlParams = []): ApiResponse {
    $provider = qs_param_string($params, 'provider');
    $set      = qs_param_string($params, 'set');
    $clear    = filter_var($params['clear'] ?? false, FILTER_VALIDATE_BOOLEAN);

    $errors = [];
    if ($provider === null || $provider === '') {
        $errors[] = ['field' => 'provider', 'reason' => 'required'];
    }
    if ($set === null || !in_array($set, QS_PROJECT_KEY_SETS, true)) {
        $errors[] = ['field' => 'set', 'reason' => 'invalid_value', 'expected' => "'preview' or 'build'"];
    }
    if (!empty($errors)) {
        return ApiResponse::create(400, 'validation.failed')
            ->withMessage('Invalid OAuth credentials request')
            ->withErrors($errors);
    }

    if (qs_oauth_provider($provider) === null) {
        return ApiResponse::create(404, 'oauth.provider.not_offered')
            ->withMessage("The installation does not offer the OAuth provider '" . substr($provider, 0, 64) . "'. listOAuthProviders lists the providers it offers.");
    }

    if ($clear) {
        $why = qs_oauth_keys_change(static function (#[\SensitiveParameter] array $keys) use ($provider, $set): array {
            unset($keys[$provider][$set]);
            if (empty($keys[$provider])) {
                unset($keys[$provider]);
            }
            return $keys;
        });
        if ($why !== '') {
            return qs_project_key_file_refusal(QS_OAUTH_KEY_FILE, $why);
        }
        return ApiResponse::create(200, 'oauth.credentials.cleared')
            ->withMessage("The $set keys for '$provider' were removed")
            ->withData(['provider' => $provider, 'set' => $set, 'client_id' => null, 'secret_set' => false]);
    }

    $clientId = qs_param_string($params, 'client_id');
    $secretGiven = array_key_exists('client_secret', $params) && $params['client_secret'] !== null && $params['client_secret'] !== '';
    $secret = $secretGiven ? qs_param_string($params, 'client_secret') : null;

    if ($clientId === null || $clientId === '') {
        $errors[] = ['field' => 'client_id', 'reason' => 'required'];
    } elseif (!qs_oauth_key_value_ok($clientId, QS_OAUTH_CLIENT_ID_MAX)) {
        $errors[] = ['field' => 'client_id', 'reason' => 'invalid_format',
            'hint' => 'At most ' . QS_OAUTH_CLIENT_ID_MAX . ' printable ASCII characters, with no space.'];
    }
    if ($secretGiven && ($secret === null || !qs_oauth_key_value_ok($secret, QS_OAUTH_CLIENT_SECRET_MAX))) {
        $errors[] = ['field' => 'client_secret', 'reason' => 'invalid_format',
            'hint' => 'A string of at most ' . QS_OAUTH_CLIENT_SECRET_MAX . ' printable ASCII characters, with no space.'];
    }

    // With no secret sent, the one the file holds is kept: whether it holds one is asked as it is changed.
    $why = qs_oauth_keys_change(static function (#[\SensitiveParameter] array $keys) use ($provider, $set, $clientId, $secretGiven, $secret, &$errors): ?array {
        $stored = $keys[$provider][$set]['client_secret'] ?? null;
        if (!$secretGiven && $stored === null) {
            $errors[] = ['field' => 'client_secret', 'reason' => 'required',
                'hint' => 'No secret is stored for this set yet. Copy it from the provider\'s console.'];
        }
        if (!empty($errors)) {
            return null;
        }
        $keys[$provider][$set] = ['client_id' => $clientId, 'client_secret' => $secretGiven ? $secret : $stored];
        return $keys;
    });
    if ($why !== '') {
        return qs_project_key_file_refusal(QS_OAUTH_KEY_FILE, $why);
    }
    if (!empty($errors)) {
        return ApiResponse::create(400, 'validation.failed')
            ->withMessage('Invalid OAuth credentials')
            ->withErrors($errors);
    }

    return ApiResponse::create(200, 'oauth.credentials.saved')
        ->withMessage("The $set keys for '$provider' were saved")
        ->withData(['provider' => $provider, 'set' => $set, 'client_id' => $clientId, 'secret_set' => true]);
}

if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_setOAuthCredentials($trimParams->params(), $trimParams->additionalParams())->send();
}
