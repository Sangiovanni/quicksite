<?php
/**
 * FormScaffoldBuilder
 *
 * Emits a full <form> subtree:
 *   <form id="<id>" method="<method>" onsubmit="{{call:validate:event,#<id>}};{{call:fetch:...}}">
 *     ...N field rows (each built by FieldRowBuilder)...
 *     <button type="submit"><textKey></button>
 *   </form>
 *
 * The headline kind. Reuses FieldRowBuilder so a row built standalone
 * (via the 'field-row' kind) is byte-identical to one inside a form
 * scaffold — same labels, same [data-error-for] hooks, same validation
 * targets.
 *
 * Config:
 *   - id              string, required  — HTML id used for the form AND
 *                                          for `[data-error-for=<name>]`
 *                                          lookups in QS.validate.
 *   - method          string, default 'POST' — HTML form method (GET/POST).
 *   - submitMode      string, default 'api' — 'api' | 'url' | 'none'.
 *                       'none' = no onsubmit handler emitted; user wires
 *                       it manually via the interaction picker.
 *   - apiId           string, required if submitMode='api'
 *   - endpointId      string, required if submitMode='api'
 *   - submitUrl       string, required if submitMode='url'
 *   - submitMethod    string, default = `method` value, when submitMode='url'.
 *   - validateOnSubmit bool, default true — prepends {{call:validate:...}}.
 *   - fetchOnSubmit    bool, default true — appends {{call:fetch:...,body=#id}}.
 *   - fields          array of FieldRow config objects (each one passed
 *                     verbatim to FieldRowBuilder::build).
 *   - submitLabelKey  string, required — textKey for the submit button.
 *
 * Notes:
 *   - The onsubmit chain compiles via the shared CallTransformer
 *     (see docs/ARCHITECTURE.md §8.0.1):
 *     `validate` runs as a sync prelude, `fetch` is awaited inside an
 *     async IIFE. Validation throw aborts the rest of the chain.
 *   - For URL mode we currently reject commas in the URL — the call
 *     parser splits args on commas. Pass query params via the URL
 *     properly (or wait for the fetch-picker overhaul which will
 *     handle escape automatically).
 *   - A PASSWORD FIELD IS NEVER SENT BY GET. A form whose method is GET
 *     writes its fields in the page's address when it submits, and a GET
 *     request carries its fields in the request's address: either way the
 *     password lands in the browser's history and the servers' logs. A
 *     scaffold that holds a password field with the method GET, or with a
 *     GET request in URL mode, is refused. The panel's wizard refuses the
 *     same before it sends (complex-form-scaffold.js), and addComplexElement
 *     refuses a password field added to a form that is already sent by GET.
 */

require_once __DIR__ . '/../ComplexElementBuilder.php';
require_once __DIR__ . '/FieldRow.php';

class FormScaffoldBuilder extends ComplexElementBuilder {
    /** The HTTP methods a URL-mode submit may use: the wizard's list. */
    public const SUBMIT_METHODS = ['POST', 'GET', 'PUT', 'PATCH', 'DELETE'];

    /** The refusal of a form sent by GET that holds a password field. */
    public const GET_FORM_PASSWORD = "A form sent by GET cannot hold a password field: its fields are written in the page's address. Choose POST.";

    /** The refusal of a password field sent by a GET request. */
    public const GET_REQUEST_PASSWORD = "A password field cannot be sent by a GET request: its fields are written in the request's address. Choose another HTTP method.";

    /** The refusal of a password field added to a form that is already sent by GET. */
    public const GET_FORM_PASSWORD_ADDED = "A password field cannot be added to a form sent by GET: its fields are written in the page's address.";

    public function kind(): string {
        return 'form-scaffold';
    }

    /**
     * Does this node, or anything under it, draw a password field?
     *
     * @param array $node a structure node, as a builder emits it
     */
    public static function holdsPasswordField(array $node): bool {
        if (strtolower((string) ($node['tag'] ?? '')) === 'input') {
            foreach ((array) ($node['params'] ?? []) as $name => $value) {
                if (strtolower((string) $name) === 'type') {
                    // The first `type` counts, as a browser keeps the first.
                    if (is_string($value) && strtolower(trim($value)) === 'password') {
                        return true;
                    }
                    break;
                }
            }
        }
        foreach ((array) ($node['children'] ?? []) as $child) {
            if (is_array($child) && self::holdsPasswordField($child)) {
                return true;
            }
        }
        return false;
    }

    public function build(array $config): array {
        $config = self::stripWizardKeys($config);

        // ---- required + defaults -----
        self::requireField($config, 'id');
        self::requireField($config, 'submitLabelKey');

        $id = (string)$config['id'];
        self::validateHtmlId($id, 'id');

        $method = strtoupper((string)($config['method'] ?? 'POST'));
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new ComplexElementBuilderException(
                "Form method must be GET or POST, got '$method'"
            );
        }

        $submitMode = (string)($config['submitMode'] ?? 'api');
        if (!in_array($submitMode, ['api', 'url', 'none'], true)) {
            throw new ComplexElementBuilderException(
                "submitMode must be 'api', 'url', or 'none' — got '$submitMode'"
            );
        }

        $validateOnSubmit = !isset($config['validateOnSubmit']) ? true : (bool)$config['validateOnSubmit'];
        $fetchOnSubmit    = !isset($config['fetchOnSubmit'])    ? true : (bool)$config['fetchOnSubmit'];

        $submitLabelKey = trim((string)$config['submitLabelKey']);
        if ($submitLabelKey === '') {
            throw new ComplexElementBuilderException("submitLabelKey cannot be empty");
        }

        // ---- fields (delegate to FieldRowBuilder for shape parity) -----
        $fieldConfigs = $config['fields'] ?? [];
        if (!is_array($fieldConfigs)) {
            throw new ComplexElementBuilderException("'fields' must be an array");
        }
        if (count($fieldConfigs) === 0) {
            throw new ComplexElementBuilderException("Form must have at least one field");
        }

        $fieldRowBuilder = new FieldRowBuilder();
        $fieldNodes = [];
        $seenNames = [];
        foreach ($fieldConfigs as $idx => $fc) {
            if (!is_array($fc)) {
                throw new ComplexElementBuilderException("Field at index $idx must be an object");
            }
            // Catch dupe names early — they'd silently break QS.validate's
            // [data-error-for=<name>] lookup (would target only the first).
            $name = $fc['name'] ?? '';
            if ($name !== '') {
                if (in_array($name, $seenNames, true)) {
                    throw new ComplexElementBuilderException(
                        "Duplicate field name '$name'. Each field must have a unique name."
                    );
                }
                $seenNames[] = $name;
            }
            try {
                $fieldNodes[] = $fieldRowBuilder->build($fc);
            } catch (ComplexElementBuilderException $e) {
                throw new ComplexElementBuilderException(
                    "Field at index $idx (name='" . ($fc['name'] ?? '') . "'): " . $e->getMessage()
                );
            }
        }

        // ---- a password field is never sent by GET -----
        $holdsPassword = false;
        foreach ($fieldNodes as $fieldNode) {
            if (self::holdsPasswordField($fieldNode)) {
                $holdsPassword = true;
                break;
            }
        }
        if ($holdsPassword && $method === 'GET') {
            throw new ComplexElementBuilderException(self::GET_FORM_PASSWORD);
        }

        // ---- submit button -----
        $submitButton = [
            'tag' => 'button',
            'params' => ['type' => 'submit'],
            'children' => [['textKey' => $submitLabelKey]]
        ];

        // ---- onsubmit chain -----
        $onsubmitCalls = [];
        if ($validateOnSubmit) {
            $onsubmitCalls[] = '{{call:validate:event,#' . $id . '}}';
        }
        if ($fetchOnSubmit && $submitMode === 'api') {
            self::requireField($config, 'apiId');
            self::requireField($config, 'endpointId');
            $apiId = (string)$config['apiId'];
            $endpointId = (string)$config['endpointId'];
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $apiId)) {
                throw new ComplexElementBuilderException("Invalid apiId '$apiId'");
            }
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $endpointId)) {
                throw new ComplexElementBuilderException("Invalid endpointId '$endpointId'");
            }
            $onsubmitCalls[] = '{{call:fetch:@' . $apiId . '/' . $endpointId . ',body=#' . $id . '}}';
        }
        if ($fetchOnSubmit && $submitMode === 'url') {
            self::requireField($config, 'submitUrl');
            $url = (string)$config['submitUrl'];
            // Comma would break the call-arg parser. Pass query params
            // properly OR wait for the fetch-picker overhaul's escape.
            if (strpos($url, ',') !== false) {
                throw new ComplexElementBuilderException(
                    "Submit URL cannot contain commas in form-scaffold MVP. " .
                    "Use the interaction picker after the form is created for richer URLs."
                );
            }
            $submitMethod = strtoupper((string)($config['submitMethod'] ?? $method));
            // The method is written into the chain as it stands, so it is one of the wizard's.
            if (!in_array($submitMethod, self::SUBMIT_METHODS, true)) {
                throw new ComplexElementBuilderException(
                    "submitMethod must be one of: " . implode(', ', self::SUBMIT_METHODS)
                );
            }
            if ($holdsPassword && $submitMethod === 'GET') {
                throw new ComplexElementBuilderException(self::GET_REQUEST_PASSWORD);
            }
            $onsubmitCalls[] = '{{call:fetch:' . $submitMethod . ',' . $url . ',body=#' . $id . '}}';
        }

        // ---- form params -----
        $formParams = [
            'id' => $id,
            'method' => $method,
        ];
        if (!empty($onsubmitCalls)) {
            $formParams['onsubmit'] = implode(';', $onsubmitCalls);
        }

        // ---- assemble -----
        return [
            'tag' => 'form',
            'params' => $formParams,
            'children' => array_merge($fieldNodes, [$submitButton])
        ];
    }

    /**
     * Each field's label, where its key has none: the field's name as a text,
     * the same in every language — `_` and `-` read as spaces, the first
     * letter capitalised (`first_name` → "First name"). The wizard names a
     * field's label key after its name, so without it the form shows the
     * missing-translation marker beside every field.
     */
    public function startingTexts(array $config): array {
        $out = [];
        $fields = (isset($config['fields']) && is_array($config['fields'])) ? $config['fields'] : [];
        foreach ($fields as $fc) {
            if (!is_array($fc)) continue;
            $name = isset($fc['name']) ? (string) $fc['name'] : '';
            $labelKey = isset($fc['labelKey']) ? trim((string) $fc['labelKey']) : '';
            if ($labelKey === '' || !preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $name)) continue;
            $text = ucfirst(trim((string) preg_replace('/[_-]+/', ' ', $name)));
            if ($text !== '') {
                $out[] = ['key' => $labelKey, 'text' => $text];
            }
        }
        return $out;
    }
}
