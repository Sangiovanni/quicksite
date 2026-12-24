<?php
/**
 * importStructureTranslations - Bulk-write translation values for a
 * complex-element subtree (currently: a Table) by pasting a CSV-shaped
 * grid in another language.
 *
 * Lets the user translate an existing table without touching its JSON
 * structure: paste a grid and each cell's value is written to the
 * translation key the corresponding table cell references.
 *
 * Counterpart to the Table wizard's Translatable paste mode (which
 * CREATES the structure + writes the FIRST language's values). This
 * command is for adding additional languages later.
 *
 * Validates that the target structure exists on the named page AND
 * that the pasted grid's dimensions match exactly. On mismatch we
 * refuse the whole write (no partials) and return a 422 with a clear
 * expected-vs-got diff so the UI can show it.
 *
 * Two cells may show one translation key. Given different words, they are
 * refused the same way, the cells named: one key holds one word.
 *
 * Currently only `kind: 'table'` is supported. Future complex elements
 * (lists, accordions) can extend the kind switch in _scanForStructure
 * and the key-generation block.
 *
 * @method POST
 * @url /management/importStructureTranslations
 * @auth required
 * @permission translation.write
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/projectLanguage.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';
require_once SECURE_FOLDER_PATH . '/src/functions/translationHelpers.php';
require_once SECURE_FOLDER_PATH . '/src/functions/componentPolicy.php';
require_once SECURE_FOLDER_PATH . '/src/functions/quota.php'; // qs_small_write_refusal / _guard

/**
 * Walk a JSON structure tree and find the first node matching a kind
 * + structureId via the `data-qs-complex` / `data-qs-complex-id` data
 * attrs stamped by complex-element builders.
 *
 * @param array $structure Parsed page JSON (array of top-level nodes).
 * @param string $kind Expected `data-qs-complex` value, e.g. 'table'.
 * @param string $structureId Expected `data-qs-complex-id` value.
 * @return array|null The matching node, or null if not found.
 */
function _scanForComplexStructure(array $structure, string $kind, string $structureId): ?array {
    foreach ($structure as $node) {
        if (!is_array($node)) continue;
        // Match: tag + data-qs-complex + data-qs-complex-id
        $params = $node['params'] ?? [];
        if (is_array($params)
            && (($params['data-qs-complex'] ?? null) === $kind)
            && (($params['data-qs-complex-id'] ?? null) === $structureId)
        ) {
            return $node;
        }
        // Recurse into children.
        $children = $node['children'] ?? null;
        if (is_array($children)) {
            $found = _scanForComplexStructure($children, $kind, $structureId);
            if ($found !== null) return $found;
        }
    }
    return null;
}

/**
 * Inspect a table node's emitted shape and return its dimensions:
 *   [ 'hasHead' => bool, 'headerCols' => int, 'bodyRows' => int, 'bodyCols' => int ]
 *
 * The col count is taken from the FIRST body row when one exists; falls
 * back to the header row when there's no body. Returns null when the
 * node doesn't look like a Table-builder-emitted table.
 */
function _measureTableDimensions(array $tableNode): ?array {
    $children = $tableNode['children'] ?? [];
    if (!is_array($children)) return null;

    $hasHead = false;
    $headerCols = 0;
    $bodyRows = 0;
    $bodyCols = 0;

    foreach ($children as $section) {
        if (!is_array($section)) continue;
        $tag = $section['tag'] ?? '';
        if ($tag === 'thead') {
            $hasHead = true;
            $tr = $section['children'][0] ?? null;
            if (is_array($tr) && is_array($tr['children'] ?? null)) {
                $headerCols = count($tr['children']);
            }
        } elseif ($tag === 'tbody') {
            $rows = $section['children'] ?? [];
            if (is_array($rows)) {
                $bodyRows = count($rows);
                $firstTr = $rows[0] ?? null;
                if (is_array($firstTr) && is_array($firstTr['children'] ?? null)) {
                    $bodyCols = count($firstTr['children']);
                }
            }
        }
        // <caption> ignored — doesn't affect dimensions.
    }

    return [
        'hasHead'    => $hasHead,
        'headerCols' => $headerCols,
        'bodyRows'   => $bodyRows,
        'bodyCols'   => $bodyCols,
    ];
}

// The words are written by the shared translation writer
// (src/functions/translationHelpers.php writeTranslationsToFile()).

/**
 * Match pasted values to the cells' own keys. A cell with no single text key
 * has no translation destination for a whole pasted value.
 *
 * @param array  $flat    key => the word the grid gives it, filled here (the last cell's, where several share a key)
 * @param array  $cellsOf key => each cell that shows it: {section, row, column, value}, rows and columns counted from 1
 * @param string $section 'header' or 'body'
 * @param int    $rowNumber the row's place in its section, from 1
 */
function _mapTableRowTranslations($cells, array $values, array &$flat, array &$cellsOf, string $section, int $rowNumber): void {
    if (!is_array($cells)) return;
    foreach ($cells as $column => $cell) {
        if (!is_array($cell) || !in_array($cell['tag'] ?? null, ['th', 'td'], true)) continue;
        $children = $cell['children'] ?? [];
        $key = $cell['textKey'] ?? (is_array($children) && count($children) === 1
            ? ($children[0]['textKey'] ?? null)
            : null);
        if (isValidTranslationKey($key) && !str_starts_with($key, '__RAW__')
            && !qs_component_is_lone_slot($key)) {
            $flat[$key] = (string)($values[$column] ?? '');
            $cellsOf[$key][] = ['section' => $section, 'row' => $rowNumber, 'column' => (int)$column + 1, 'value' => $flat[$key]];
        }
    }
}

/**
 * The keys several cells show and the grid gives different words: one key holds one word, so writing any of
 * them would lose the others without a word. Cells of one key given the same word are no conflict.
 *
 * @return list<array{key: string, cells: list<array>}>
 */
function _sharedKeyConflicts(array $cellsOf): array {
    $conflicts = [];
    foreach ($cellsOf as $key => $cells) {
        if (count(array_unique(array_column($cells, 'value'))) > 1) {
            $conflicts[] = ['key' => (string)$key, 'cells' => $cells];
        }
    }
    return $conflicts;
}

/**
 * @param array $params Body: route, kind, structureId, language, header[], rows[][]
 * @param array $urlParams (unused)
 * @return ApiResponse
 */
function __command_importStructureTranslations(array $params = [], array $urlParams = []): ApiResponse {
    // ---- validation ------------------------------------------------------
    $required = ['route', 'kind', 'structureId', 'language', 'rows'];
    $missing = [];
    foreach ($required as $f) {
        if (!isset($params[$f]) || ($params[$f] === '' && $params[$f] !== 0)) {
            $missing[] = $f;
        }
    }
    if (!empty($missing)) {
        return ApiResponse::create(400, 'validation.required')
            ->withMessage('Missing required parameters: ' . implode(', ', $missing))
            ->withErrors(array_map(fn($f) => ['field' => $f, 'reason' => 'missing'], $missing));
    }

    // Each of the four names one value. One that is neither a string nor a number (a list,
    // a boolean) is refused before a cast reads it as "Array" or "1": the answer the page-name
    // rule gives a page name of the wrong type, for all four alike.
    foreach (['route', 'kind', 'structureId', 'language'] as $f) {
        if (!is_string($params[$f]) && !is_int($params[$f]) && !is_float($params[$f])) {
            return ApiResponse::create(400, 'validation.invalid_type')
                ->withMessage("The {$f} parameter must be a string.")
                ->withErrors([['field' => $f, 'reason' => 'invalid_type', 'expected' => 'string']]);
        }
    }

    $route = (string)$params['route'];
    $kind = (string)$params['kind'];
    $structureId = (string)$params['structureId'];
    $language = (string)$params['language'];
    $header = $params['header'] ?? [];
    $rows = $params['rows'];

    // Only 'table' supported today; the design anticipates expanding to
    // list / accordion / etc. as more kinds become
    // CSV-shaped. Reject unknown kinds now so a future addition forces an
    // explicit code change.
    if ($kind !== 'table') {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Unsupported kind '$kind'. Currently only 'table' is supported.")
            ->withErrors([['field' => 'kind', 'value' => $kind, 'allowed' => ['table']]]);
    }

    // structureId must match the HTML-id format we stamp on Table builds.
    if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $structureId)) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage("Invalid structureId '$structureId' — must start with a letter and use letters, digits, hyphens, underscores.")
            ->withErrors([['field' => 'structureId', 'value' => $structureId]]);
    }

    if (!is_array($header)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("'header' must be an array (empty when the table has no <thead>).")
            ->withErrors([['field' => 'header', 'reason' => 'must be array']]);
    }
    if (!is_array($rows) || count($rows) === 0) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("'rows' must be a non-empty array.")
            ->withErrors([['field' => 'rows', 'reason' => 'must be non-empty array']]);
    }
    foreach ($rows as $rIdx => $row) {
        if (!is_array($row)) {
            return ApiResponse::create(400, 'validation.invalid_value')
                ->withMessage("Row $rIdx must be an array of cell strings.")
                ->withErrors([['field' => "rows[$rIdx]", 'reason' => 'must be array']]);
        }
    }

    // A cell's value becomes a translation: a text or a number, or nothing (null), which
    // writes an empty word. A list written as one would be the word "Array".
    foreach (['header' => $header] + array_combine(array_map(fn($r) => "rows[$r]", array_keys($rows)), $rows) as $place => $cells) {
        foreach ($cells as $cIdx => $cell) {
            if ($cell !== null && !is_string($cell) && !is_int($cell) && !is_float($cell)) {
                return qs_type_refusal("{$place}[{$cIdx}]");
            }
        }
    }

    // Language must be configured.
    $configuredLangs = qs_project_language_codes();
    if (!in_array($language, $configuredLangs, true)) {
        return ApiResponse::create(400, 'validation.invalid_value')
            ->withMessage("Language '$language' is not in this project's configured languages.")
            ->withErrors([['field' => 'language', 'value' => $language, 'allowed' => $configuredLangs]]);
    }

    // ---- locate the page + structure -------------------------------------
    // The one page-name rule every command shares (qs_page_name_refusal()).
    $refusal = qs_page_name_refusal($route, 'route');
    if ($refusal !== null) {
        return $refusal;
    }
    $jsonFile = resolvePageJsonPath($route);
    if ($jsonFile === null) {
        return ApiResponse::create(404, 'route.not_found')
            ->withMessage("Page '$route' does not exist (no JSON file found).");
    }
    $jsonContent = @file_get_contents($jsonFile);
    if ($jsonContent === false) {
        return ApiResponse::create(500, 'server.file_read_failed')
            ->withMessage('Failed to read page JSON file.');
    }
    $structure = json_decode($jsonContent, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($structure)) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage('Page JSON file is malformed: ' . json_last_error_msg());
    }

    $tableNode = _scanForComplexStructure($structure, $kind, $structureId);
    if ($tableNode === null) {
        return ApiResponse::create(404, 'structure.not_found')
            ->withMessage("No <table data-qs-complex='table' data-qs-complex-id='$structureId'> found on page '$route'. The table may predate these markers — re-create it with the Table wizard so the markers get stamped, then delete the old one.");
    }

    // ---- validate dimensions ---------------------------------------------
    $dims = _measureTableDimensions($tableNode);
    if ($dims === null) {
        return ApiResponse::create(500, 'server.internal_error')
            ->withMessage("Could not measure dimensions of <table data-qs-complex-id='$structureId'>.");
    }

    $pastedHeader = count($header);
    $pastedBody = count($rows);
    $pastedCols = 0;
    foreach ($rows as $r) {
        $w = count($r);
        if ($w > $pastedCols) $pastedCols = $w;
    }
    // Also consider the header's width when computing pasted cols.
    if ($pastedHeader > $pastedCols) $pastedCols = $pastedHeader;

    $expectedHeader = $dims['hasHead'] ? $dims['headerCols'] : 0;
    $expectedBody = $dims['bodyRows'];
    $expectedCols = max($dims['headerCols'], $dims['bodyCols']);

    // Hard checks: header presence/count + body row count.
    // The PER-ROW column count is NOT a hard check — the write loop
    // below safely pads short rows with empty strings and truncates
    // long rows beyond $expectedCols. The frontend live-validation
    // surfaces per-row variance as a warning so the user is aware
    // before they click Apply, but the backend accepts and writes
    // the deterministic result. Keeping these checks symmetric.
    $diffs = [];
    if ($pastedHeader !== $expectedHeader) {
        $diffs[] = "header columns: expected $expectedHeader, got $pastedHeader"
            . (!$dims['hasHead'] ? ' (table has no <thead> — omit the header row)' : '');
    }
    if ($pastedBody !== $expectedBody) {
        $diffs[] = "body rows: expected $expectedBody, got $pastedBody";
    }
    if (!empty($diffs)) {
        return ApiResponse::create(422, 'validation.dimension_mismatch')
            ->withMessage('Pasted grid dimensions do not match the existing table. ' . implode('; ', $diffs) . '.')
            ->withData([
                'expected' => [
                    'hasHead'    => $dims['hasHead'],
                    'headerCols' => $expectedHeader,
                    'bodyRows'   => $expectedBody,
                    'cols'       => $expectedCols,
                ],
                'got' => [
                    'headerCols' => $pastedHeader,
                    'bodyRows'   => $pastedBody,
                    'cols'       => $pastedCols,
                ],
                'diffs' => $diffs,
            ]);
    }

    // ---- build the flat translation map ----------------------------------
    $flat = [];
    $cellsOf = [];
    foreach ($tableNode['children'] as $section) {
        if (($section['tag'] ?? '') === 'thead') {
            _mapTableRowTranslations($section['children'][0]['children'] ?? [], $header, $flat, $cellsOf, 'header', 1);
        } elseif (($section['tag'] ?? '') === 'tbody' && is_array($section['children'] ?? null)) {
            foreach ($section['children'] as $r => $row) {
                _mapTableRowTranslations($row['children'] ?? [], $rows[$r] ?? [], $flat, $cellsOf, 'body', (int)$r + 1);
            }
        }
    }

    $conflicts = _sharedKeyConflicts($cellsOf);
    if ($conflicts !== []) {
        $said = array_map(static fn(array $conflict): string => "'{$conflict['key']}' (" . implode(', ', array_map(
            static fn(array $cell): string => ($cell['section'] === 'header' ? 'header' : "row {$cell['row']}") . " column {$cell['column']}",
            $conflict['cells'])) . ')', $conflicts);
        return ApiResponse::create(422, 'validation.shared_key')
            ->withMessage('Cells that show the same translation key hold different words in the pasted grid: ' . implode('; ', $said)
                . '. A key holds one word: nothing was written.')
            ->withData(['conflicts' => $conflicts]);
    }

    if ($flat !== []) {
        $written = writeTranslationsToFile($language, convertDotNotationToNested($flat), false);
        if (!$written['ok']) {
            return qs_translation_write_refusal_response($written);
        }
    }

    return ApiResponse::create(200, 'operation.success')
        ->withMessage('Translations imported for "' . $structureId . '" (' . $language . ').')
        ->withData([
            'route'       => $route,
            'kind'        => $kind,
            'structureId' => $structureId,
            'language'    => $language,
            'keysWritten' => count($flat),
            'dimensions'  => [
                'hasHead'    => $dims['hasHead'],
                'headerCols' => $expectedHeader,
                'bodyRows'   => $expectedBody,
                'cols'       => $expectedCols,
            ],
        ]);
}

// Direct API call handler
if (!defined('COMMAND_INTERNAL_CALL')) {
    require_once SECURE_FOLDER_PATH . '/src/classes/TrimParametersManagement.php';
    $trimParams = new TrimParametersManagement();
    __command_importStructureTranslations($trimParams->params(), $trimParams->additionalParams())->send();
}
