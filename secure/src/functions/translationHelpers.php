<?php
require_once __DIR__ . '/utilsManagement.php'; // qs_json_write
/**
 * translationHelpers.php — pure helpers + callable writer for translation files
 *
 * Extracted from setTranslationKeys.php (and adopted by importStructureTranslations.php)
 * so future translation-writing commands get the same plumbing for free instead of
 * inlining duplicates. The collision-detection + string-vs-branch rule is identical
 * to setTranslationKeys' merge behaviour: a key may be a leaf string OR a parent of
 * nested keys, never both — every mainstream i18n library (i18next, Rails I18n,
 * Symfony Translation, gettext via context) enforces the same constraint.
 *
 * Loading is idempotent — guarded so commands can include both this and the
 * caller's own translation-related helpers without double-declaration errors.
 */

if (!function_exists('convertDotNotationToNested')) {

/**
 * Translation-key validity check — single source of truth.
 *
 * Permissive on purpose. The runtime Translator + setTranslationKeys +
 * the JSON storage all accept any non-empty string as a key. Per-character
 * regexes (the old `translation_key_simple` pattern) tried to enforce
 * `[a-zA-Z0-9._-]+$` but real keys legitimately include:
 *   - `/` for nested-route titles (e.g. page.titles.documentation/commands)
 *   - `$` for component template variables (e.g. reassurance-item1.$icon)
 *   - any UTF-8 character a translator chose for an identifier
 * Trying to keep a character whitelist was whack-a-mole — every new
 * legitimate pattern broke deleteTranslationKeys. This helper replaces
 * the per-character rule with the minimal security floor.
 *
 * Returns true iff `$key` is a string, non-empty after trim, and
 * contains no null byte (PHP's filesystem path-traversal sentinel).
 * The dot-notation key never reaches a filesystem path — only the
 * `language` param does, which is validated separately — so we don't
 * need to block `..` or `/` here.
 */
function isValidTranslationKey($key): bool {
    if (!is_string($key)) return false;
    if (trim($key) === '') return false;
    if (strpos($key, "\0") !== false) return false;
    return true;
}

/**
 * Convert flat dot-notation keys to a nested structure.
 * {"menu.home": "Home"} → {"menu": {"home": "Home"}}
 */
function convertDotNotationToNested(array $flat): array {
    $nested = [];
    foreach ($flat as $key => $value) {
        if (strpos((string)$key, '.') !== false) {
            $parts = explode('.', (string)$key);
            $current = &$nested;
            $lastIndex = count($parts) - 1;
            foreach ($parts as $i => $part) {
                if ($i === $lastIndex) {
                    $current[$part] = $value;
                } else {
                    if (!isset($current[$part]) || !is_array($current[$part])) {
                        $current[$part] = [];
                    }
                    $current = &$current[$part];
                }
            }
            unset($current);
        } else {
            if (is_array($value)) {
                $nested[$key] = convertDotNotationToNested($value);
            } else {
                $nested[$key] = $value;
            }
        }
    }
    return $nested;
}

/**
 * Recursively merge new translations into existing.
 * New values overwrite existing leaves; nested branches recurse;
 * unspecified keys are preserved.
 */
function mergeTranslations(array $existing, array $new): array {
    foreach ($new as $key => $value) {
        if (is_array($value) && isset($existing[$key]) && is_array($existing[$key])) {
            $existing[$key] = mergeTranslations($existing[$key], $value);
        } else {
            $existing[$key] = $value;
        }
    }
    return $existing;
}

/**
 * Strip keys carrying unresolved `{{` component placeholders. Those are
 * authoring artifacts and must never reach a translation file.
 */
function sanitizePlaceholderKeys(array $data): array {
    $clean = [];
    foreach ($data as $key => $value) {
        if (is_string($key) && strpos($key, '{{') !== false) {
            continue;
        }
        $clean[$key] = is_array($value) ? sanitizePlaceholderKeys($value) : $value;
    }
    return $clean;
}

/**
 * A translation tree's words alone: what is neither a word (Translator::isWord()) nor a group is left out, so it is
 * never written over the word a file holds. A group left with nothing goes with what it held. A list is a group whose
 * words are named by their place (`steps.0`), as a file stores keys that are numbers.
 *
 * @param list<array{key: string, reason: string, type: string}> $leftOut OUT: each one left out, by its dotted key
 */
function qs_translation_keep_words(array $tree, array &$leftOut, string $prefix = ''): array {
    require_once __DIR__ . '/../classes/Translator.php'; // isWord
    $words = [];
    foreach ($tree as $key => $value) {
        if (is_array($value)) {
            $group = qs_translation_keep_words($value, $leftOut, $prefix . $key . '.');
            if ($group !== [] || $value === []) {
                $words[$key] = $group;
            }
        } elseif (Translator::isWord($value)) {
            $words[$key] = $value;
        } else {
            $leftOut[] = ['key' => $prefix . $key, 'reason' => 'not_text', 'type' => $value === null ? 'null' : gettype($value)];
        }
    }
    return $words;
}

/**
 * Walk the incoming payload against the existing tree to detect
 * string-vs-branch collisions at the same path. Returns an array of
 * collision descriptors; [] = clean.
 */
function detectTranslationCollisions(array $existing, array $new, string $pathPrefix = ''): array {
    $collisions = [];
    foreach ($new as $key => $value) {
        if (!isset($existing[$key])) continue;
        $path = $pathPrefix === '' ? (string)$key : ($pathPrefix . '.' . $key);
        $existingIsLeaf = !is_array($existing[$key]);
        $newIsLeaf = !is_array($value);

        if ($existingIsLeaf && !$newIsLeaf) {
            $childKey = is_array($value) ? array_key_first($value) : '';
            $newSiblingPath = $pathPrefix === '' ? (string)$childKey : ($pathPrefix . '.' . $childKey);
            $collisions[] = [
                'path' => $path,
                'existingShape' => 'string',
                'newShape' => 'nested branch',
                'suggestion' =>
                    "Key '$path' is already a string. Translation systems can't "
                    . "make it BOTH a string AND a parent of nested keys at the "
                    . "same time. Options: (a) rename the new key as a sibling — "
                    . "e.g. '" . $newSiblingPath . "' instead of '" . $path . "." . $childKey . "'; "
                    . "or (b) delete the existing string at '$path' first, then re-add it as a branch."
            ];
        } elseif (!$existingIsLeaf && $newIsLeaf) {
            $collisions[] = [
                'path' => $path,
                'existingShape' => 'nested branch',
                'newShape' => 'string',
                'suggestion' =>
                    "Key '$path' is already a branch with nested sub-keys. "
                    . "Overwriting it with a string would silently drop those children. "
                    . "Options: (a) rename the new string to a sibling like '$path.text' or '$path.value'; "
                    . "or (b) delete the existing branch at '$path' first via deleteTranslationKeys, then re-add the string."
            ];
        } elseif (!$existingIsLeaf && !$newIsLeaf) {
            foreach (detectTranslationCollisions($existing[$key], $value, $path) as $sub) {
                $collisions[] = $sub;
            }
        }
        // else: both leaves — standard merge, no collision.
    }
    return $collisions;
}

/**
 * Count net additions/updates between existing and new payloads (for
 * reporting in the command's response). Mutates $added / $updated by
 * reference. Brand-new keys count as additions; matched paths with
 * different leaf values count as updates; nested arrays recurse.
 */
function countTranslationChanges(array $existing, array $new, int &$added, int &$updated): void {
    foreach ($new as $key => $value) {
        if (!isset($existing[$key])) {
            if (is_array($value)) {
                $added += countNestedTranslationKeys($value);
            } else {
                $added++;
            }
        } elseif (is_array($value) && is_array($existing[$key])) {
            countTranslationChanges($existing[$key], $value, $added, $updated);
        } elseif ($existing[$key] !== $value) {
            $updated++;
        }
    }
}

/**
 * Count leaf keys recursively. Helper for countTranslationChanges when
 * a whole branch is newly added.
 */
function countNestedTranslationKeys(array $arr): int {
    $count = 0;
    foreach ($arr as $value) {
        if (is_array($value)) {
            $count += countNestedTranslationKeys($value);
        } else {
            $count++;
        }
    }
    return $count;
}

/**
 * The named groups of a translation tree, as a tree of their own: each path is dotted ('consent',
 * 'storage.desc'), and a path the tree does not hold is skipped.
 */
function qs_translation_groups(array $tree, array $paths): array {
    $groups = [];
    foreach ($paths as $path) {
        $parts = explode('.', $path);
        $value = $tree;
        foreach ($parts as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                continue 2;
            }
            $value = $value[$part];
        }
        foreach (array_reverse($parts) as $part) {
            $value = [$part => $value];
        }
        $groups = mergeTranslations($groups, $value);
    }
    return $groups;
}

/**
 * Whether a write or a removal in a language is also made in default.json, the words a page reads when its language
 * has no file of its own: every one on a one-language project, so its pages read it; on a multilingual project the
 * default language's alone, so default.json never holds whichever language was written last; never for 'default'
 * itself. THE rule: the shared writer (writeTranslationsToFile()), a word's removal (qs_translation_remove_word()) and
 * deleteTranslationKeys ask it, so a word set and a word deleted keep the two files the same way.
 */
function qs_translation_copies_to_default(string $lang): bool {
    require_once __DIR__ . '/projectLanguage.php';
    return $lang !== 'default' && (!qs_project_is_multilingual() || $lang === qs_project_default_language());
}

/**
 * Delete a key - handles both flat keys and dot notation for nested
 * First checks if the exact key exists at root level (flat key like "menu.home")
 * Then tries to delete via nested path (menu -> home)
 * Replacement drops only words. An explicit deletion may also target a group.
 */
function qs_translation_delete_tree_key(array &$array, string $dotKey, bool $wordsOnly = false): bool {
    // First, check if this exact key exists at root level (flat key)
    if (isset($array[$dotKey])) {
        if ($wordsOnly && is_array($array[$dotKey])) return false;
        unset($array[$dotKey]);
        return true;
    }

    // Then try nested deletion using dot notation
    $keys = explode('.', $dotKey);
    $lastKey = array_pop($keys);

    $current = &$array;
    foreach ($keys as $key) {
        if (!is_array($current) || !isset($current[$key])) {
            return false; // Path doesn't exist
        }
        $current = &$current[$key];
    }

    // A numeric segment can index a string, but only a group has keys to delete.
    if (is_array($current) && isset($current[$lastKey]) && (!$wordsOnly || !is_array($current[$lastKey]))) {
        unset($current[$lastKey]);
        return true;
    }

    return false;
}

// Clean up empty parent objects after deletion
function qs_translation_clean_empty_groups(array &$array): void {
    foreach ($array as $key => &$value) {
        if (is_array($value)) {
            qs_translation_clean_empty_groups($value);
            if (empty($value)) {
                unset($array[$key]);
            }
        }
    }
}

/**
 * The dotted names of the words, whether a file stores a dotted key or a nested group.
 *
 * @return array<string|int, true>
 */
function qs_translation_word_paths(array $tree, string $prefix = ''): array {
    $paths = [];
    foreach ($tree as $key => $value) {
        $path = $prefix . $key;
        if (is_array($value)) {
            $paths += qs_translation_word_paths($value, $path . '.');
        } else {
            $paths[$path] = true;
        }
    }
    return $paths;
}

/**
 * Remove the copies of words that a replace drops from its language file.
 * A protected word may exist in the fallback alone.
 */
function qs_translation_prune_replaced(array $fallback, array $current, array $replacement, array $keep): array {
    $retained = qs_translation_word_paths($replacement) + qs_translation_word_paths(qs_translation_groups($fallback, $keep));
    $removed = false;
    foreach (array_diff_key(qs_translation_word_paths($current), $retained) as $path => $_) {
        if (qs_translation_delete_tree_key($fallback, (string) $path, wordsOnly: true)) {
            $removed = true;
        }
    }
    if ($removed) {
        qs_translation_clean_empty_groups($fallback);
    }
    return $fallback;
}

/**
 * Load → optional collision check → merge → write a translation file,
 * with its copy into default.json (every write on a one-language project,
 * a write in the default language alone on a multilingual one), checked
 * for clashes as the language's file is. Callers handle higher-level input
 * validation (language code format, payload depth/size) — this function
 * assumes both inputs are already trusted.
 *
 * What is no word is left out (qs_translation_keep_words()), and what the file
 * holds under its key stays, in a replace too.
 *
 * Return shape:
 *   success: ['ok' => true, 'file' => string, 'keysAdded' => int,
 *             'keysUpdated' => int, 'defaultSynced' => bool,
 *             'merged' => array, 'leftOut' => list (qs_translation_keep_words())]
 *   collision: ['ok' => false, 'reason' => 'collisions',
 *               'collisions' => array]
 *   io / encode failure: ['ok' => false,
 *                         'reason' => 'json_encode_failed' | 'file_write_failed',
 *                         'message' => string]
 *   size check refused: ['ok' => false, 'reason' => 'refused',
 *                        'response' => ApiResponse (the 413 / 507 to answer),
 *                        'message' => string] — every file the command
 *                        wrote is put back (qs_small_write_guard)
 */
function writeTranslationsToFile(string $language, array $newNested, bool $replaceMode = false, array $keep = []): array {
    $translationsFile = PROJECT_PATH . '/translate/' . $language . '.json';

    $leftOut = [];
    $newNested = qs_translation_keep_words($newNested, $leftOut);
    if ($replaceMode) {
        $keep = [...$keep, ...array_column($leftOut, 'key')];
    }

    $current = is_file($translationsFile) ? json_decode((string) @file_get_contents($translationsFile), true) : null;
    $current = is_array($current) ? $current : null;

    $defaultFile = PROJECT_PATH . '/translate/default.json';
    $copiesToDefault = qs_translation_copies_to_default($language);
    $defaultBeforeReplace = [];
    if ($copiesToDefault && is_file($defaultFile)) {
        $decoded = json_decode((string) @file_get_contents($defaultFile), true);
        $defaultBeforeReplace = is_array($decoded) ? $decoded : [];
    }

    // A one-language project's words can live only in its fallback file.
    $prior = $current ?? ($copiesToDefault && !qs_project_is_multilingual() ? $defaultBeforeReplace : []);

    // Only merge mode counts matches against the existing language file.
    $existingTranslations = $replaceMode ? [] : ($current ?? []);
    if ($replaceMode && $keep !== []) {
        $newNested = mergeTranslations(qs_translation_groups($prior, $keep), $newNested);
    }

    // Collision check (merge mode only). In replace mode we're nuking
    // the file, so by definition no pre-existing shape can clash.
    if (!$replaceMode && !empty($existingTranslations)) {
        $collisions = detectTranslationCollisions($existingTranslations, $newNested);
        if (!empty($collisions)) {
            return [
                'ok' => false,
                'reason' => 'collisions',
                'collisions' => $collisions,
            ];
        }
    }

    // Merge + change counts
    $mergedTranslations = $replaceMode
        ? $newNested
        : mergeTranslations($existingTranslations, $newNested);

    $keysAdded = 0;
    $keysUpdated = 0;
    countTranslationChanges($existingTranslations, $newNested, $keysAdded, $keysUpdated);

    // Encode
    $jsonContent = json_encode(
        $mergedTranslations,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    if ($jsonContent === false) {
        return [
            'ok' => false,
            'reason' => 'json_encode_failed',
            'message' => 'Failed to encode translations to JSON',
        ];
    }

    // The copy into default.json, the words a language without a file of its own reads: on a one-language
    // project every write, so its pages read it; on a multilingual project a write in the default language
    // alone, so it never holds whichever language was written last. It takes the same clash check as the
    // language's file, before anything is written: a word there is never silently replaced by a group, nor
    // a group by a word.
    $defaultJsonContent = false;
    if ($copiesToDefault) {
        $existingDefault = $replaceMode
            ? qs_translation_prune_replaced($defaultBeforeReplace, $prior, $newNested, $keep)
            : $defaultBeforeReplace;
        $collisions = detectTranslationCollisions($existingDefault, $newNested);
        if (!empty($collisions)) {
            foreach ($collisions as &$collision) {
                $collision['suggestion'] = "In the words of 'default' (the file a page reads when its language has none of its own): "
                    . $collision['suggestion'];
            }
            unset($collision);
            return [
                'ok' => false,
                'reason' => 'collisions',
                'collisions' => $collisions,
            ];
        }
        $mergedDefault = mergeTranslations($existingDefault, $newNested);
        if ($mergedDefault !== $defaultBeforeReplace) {
            $defaultJsonContent = json_encode(
                $mergedDefault,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
    }

    // The size check, write by write (qs_small_write_guard): this writer also
    // runs inside chains of helpers, and a refusal takes back every file the
    // command wrote before it — this language file included.
    require_once __DIR__ . '/quota.php';
    $refused = static function (): array {
        $refusal = qs_small_write_refused();
        return [
            'ok' => false,
            'reason' => 'refused',
            'response' => $refusal,
            'message' => $refusal !== null ? (string)($refusal->toArray()['message'] ?? '') : '',
        ];
    };

    if (!qs_small_write_guard($translationsFile, strlen($jsonContent))) {
        return $refused();
    }
    // Ensure directory exists (importStructureTranslations relied on this)
    $translateDir = dirname($translationsFile);
    if (!is_dir($translateDir)) {
        @mkdir($translateDir, 0755, true);
    }

    if (file_put_contents($translationsFile, $jsonContent, LOCK_EX) === false) {
        return [
            'ok' => false,
            'reason' => 'file_write_failed',
            'message' => 'Failed to write translation file',
        ];
    }

    $defaultUpdated = false;
    if ($defaultJsonContent !== false) {
        if (!qs_small_write_guard($defaultFile, strlen($defaultJsonContent))) {
            return $refused();
        }
        $defaultUpdated = file_put_contents($defaultFile, $defaultJsonContent, LOCK_EX) !== false;
        if ($replaceMode && !$defaultUpdated) {
            qs_small_write_rollback(qs_small_write_journal());
            return [
                'ok' => false,
                'reason' => 'file_write_failed',
                'message' => 'Failed to write default translations',
            ];
        }
    }

    return [
        'ok' => true,
        'file' => $translationsFile,
        'keysAdded' => $keysAdded,
        'keysUpdated' => $keysUpdated,
        'defaultSynced' => $defaultUpdated,
        'merged' => $mergedTranslations,
        'leftOut' => $leftOut,
    ];
}

/**
 * The answer to a write writeTranslationsToFile() refused, for a command that writes other files around it
 * (a registry, the words of a move): every file the command wrote through the size check is put back first
 * (qs_small_write_rollback(), as editAsset takes back a failed write), so a refused command changes nothing.
 * A size refusal is answered as itself, its files already put back by qs_small_write_guard(); a clash as
 * setTranslationKeys answers it: 400 validation.invalid_format, the first collision's suggestion as the
 * message, the collisions in errors and in data; a failed encode or write a 500.
 *
 * @param array $result writeTranslationsToFile()'s answer, ok false
 * @param array $data   what the command adds to its answer's data beside the collisions (its language, say)
 */
function qs_translation_write_refusal_response(array $result, array $data = []): ApiResponse {
    require_once __DIR__ . '/quota.php';
    require_once __DIR__ . '/../classes/ApiResponse.php';
    $reason = (string) ($result['reason'] ?? '');
    if ($reason === 'refused') {
        $response = $result['response'] ?? qs_small_write_refused();
        if ($response instanceof ApiResponse) {
            return $response;
        }
    }
    qs_small_write_rollback(qs_small_write_journal());
    if ($reason === 'collisions' && !empty($result['collisions'])) {
        return ApiResponse::create(400, 'validation.invalid_format')
            ->withMessage((string) ($result['collisions'][0]['suggestion'] ?? ''))
            ->withErrors($result['collisions'])
            ->withData(['collisions' => $result['collisions']] + $data);
    }
    if ($reason === 'json_encode_failed') {
        $response = ApiResponse::create(500, 'server.internal_error')
            ->withMessage((string) ($result['message'] ?? 'Failed to encode translations to JSON'));
        return $data !== [] ? $response->withData($data) : $response;
    }
    $response = ApiResponse::create(500, 'server.file_write_failed')
        ->withMessage((string) ($result['message'] ?? 'Failed to write translation file'));
    return $data !== [] ? $response->withData($data) : $response;
}

/**
 * Carry a project's words from the file its pages read into the file they read next, as its language count crosses
 * two: addLang taking one language to two carries default.json into the default language's file (which it then
 * copies for the language added), deleteLang taking two to one carries the default language's file into default.json.
 * One function, so the two crossings follow one rule.
 *
 * The words the site showed win: where both files hold a word at a key, the receiving file takes the sending one's (the
 * receiving file's was not shown until the crossing, and stays unshown no longer). A key only the receiving file holds
 * stays. A key that is a word in one file and a group of words in the other refuses the crossing with nothing written
 * (the shared writer's clash check), the clash's words naming both files. A file that is there but cannot be read as a
 * JSON object refuses it too: its words are never written over.
 *
 * Written through the shared writer, in merge mode (its size check; on a one-language project its copy into
 * default.json, which adds nothing: the words come from there).
 *
 * @param string $from 'default' or a language code: the file the pages read until the crossing
 * @param string $to   'default' or a language code: the file they read after it
 * @return array ok true: ['direction' => "<from>.json → <to>.json", 'added' => int, 'replaced' => int] (the words
 *               written where the receiving file had none, and where it had another); ok false: the writer's refusal, or
 *               ['reason' => 'unreadable', 'message' => …], for qs_translation_write_refusal_response()
 */
function qs_translation_carry_words(string $from, string $to): array {
    $read = static function (string $name): ?array {
        $file = PROJECT_PATH . '/translate/' . $name . '.json';
        if (!is_file($file)) {
            return [];
        }
        $tree = json_decode((string) @file_get_contents($file), true);
        return is_array($tree) ? $tree : null;
    };
    $direction = "$from.json → $to.json";
    $source = $read($from);
    $target = $read($to);
    foreach ([$from => $source, $to => $target] as $name => $tree) {
        if ($tree === null) {
            return ['ok' => false, 'reason' => 'unreadable',
                'message' => "translate/$name.json cannot be read as a JSON object, so its words cannot be carried ($direction): nothing was changed."];
        }
    }
    $added = 0;
    $replaced = 0;
    $words = qs_translation_carry_delta($source, $target, $added, $replaced);
    if ($words !== []) {
        $written = writeTranslationsToFile($to, $words, false);
        if (!$written['ok']) {
            foreach ($written['collisions'] ?? [] as $i => $collision) {
                $written['collisions'][$i]['suggestion'] = "Carrying the words of $from.json into $to.json, which holds another shape at this key: "
                    . $collision['suggestion'];
            }
            return $written;
        }
    }
    return ['ok' => true, 'direction' => $direction, 'added' => $added, 'replaced' => $replaced];
}

/**
 * What qs_translation_carry_words() writes: every word of $from that $to lacks or holds differently, as a tree. A key
 * whose shape differs (a word in one, a group in the other) is kept in it, for the writer's clash check to refuse.
 * $added and $replaced count the words written where $to had none and where it had another.
 */
function qs_translation_carry_delta(array $from, array $to, int &$added, int &$replaced): array {
    $delta = [];
    foreach ($from as $key => $value) {
        $there = array_key_exists($key, $to);
        if (is_array($value)) {
            if ($there && is_array($to[$key])) {
                $sub = qs_translation_carry_delta($value, $to[$key], $added, $replaced);
                if ($sub !== []) {
                    $delta[$key] = $sub;
                }
            } else {
                $delta[$key] = $value;
                if (!$there) {
                    $added += countNestedTranslationKeys($value);
                }
            }
        } elseif (!$there) {
            $delta[$key] = $value;
            $added++;
        } elseif (is_array($to[$key]) || $to[$key] !== $value) {
            $delta[$key] = $value;
            if (!is_array($to[$key])) {
                $replaced++;
            }
        }
    }
    return $delta;
}

/**
 * The project's languages a write of a site's words reaches, the default language first, each with the word file its pages
 * read (where a word to copy is read from). On a multilingual project: the default language, and every other listed language
 * that has a file of its own, each reading its own (a listed language with none reads default.json, which the default
 * language's write is copied into, so no file is made for it). On a one-language project: its language, read from
 * default.json. duplicateNode and insertSnippet write their words language by language through it.
 *
 * @return list<array{lang: string, source: string}> source: a language code, or 'default' for default.json
 */
function qs_translation_write_languages(): array {
    require_once __DIR__ . '/projectLanguage.php';
    require_once __DIR__ . '/../classes/RegexPatterns.php';
    $default = qs_project_default_language();
    if (!qs_project_is_multilingual()) {
        return [['lang' => $default, 'source' => 'default']];
    }
    $dir = PROJECT_PATH . '/translate';
    $languages = [['lang' => $default, 'source' => is_file("$dir/$default.json") ? $default : 'default']];
    foreach (qs_project_language_codes() as $code) {
        if ($code !== $default && RegexPatterns::match('language_code', $code) && is_file("$dir/$code.json")) {
            $languages[] = ['lang' => $code, 'source' => $code];
        }
    }
    return $languages;
}

/**
 * A generated key's empty word: what editNode, addComponentToNode and duplicateNode (without copyTranslations) give a key
 * they make. Written in the project's default language through the shared writer (its clash check, and its copy into
 * default.json, which a write in the default language always takes), only where neither that language's file nor
 * default.json holds a text at the key: a word already there is kept. A key whose place holds a group, or under a
 * parent that holds a word, is refused by the writer's clash check, as any other write is.
 *
 * @param list<string> $keys the keys the command generated
 * @return array{refused: ?array, created: list<string>} refused: writeTranslationsToFile()'s answer when it refused, for
 *         qs_translation_write_refusal_response(); created: the keys given an empty word, in their order
 */
function qs_translation_write_empty_words(array $keys): array {
    require_once __DIR__ . '/projectLanguage.php';
    $lang = qs_project_default_language();
    $flat = [];
    foreach ($keys as $key) {
        if (!is_string($key) || !isValidTranslationKey($key) || array_key_exists($key, $flat)) {
            continue;
        }
        if (translationGetKey($lang, $key) !== null || translationGetKey('default', $key) !== null) {
            continue;
        }
        $flat[$key] = '';
    }
    if ($flat === []) {
        return ['refused' => null, 'created' => []];
    }
    $written = writeTranslationsToFile($lang, convertDotNotationToNested($flat), false);
    return $written['ok'] ? ['refused' => null, 'created' => array_keys($flat)] : ['refused' => $written, 'created' => []];
}

/**
 * Read a single dot-notation key from translate/<lang>.json. Returns null if the
 * file is missing/invalid, the key is absent, or the value is no word (Translator::isWord()). Reads
 * ONLY that language file (no fallback) — callers layer their own fallback.
 */
function translationGetKey(string $lang, string $dotKey): ?string {
    $file = PROJECT_PATH . '/translate/' . $lang . '.json';
    if (!file_exists($file)) return null;
    $decoded = json_decode((string) @file_get_contents($file), true);
    if (!is_array($decoded)) return null;
    return qs_translation_tree_text($decoded, $dotKey);
}

/** The stored text at a nested key, with no fallback or normalization. */
function qs_translation_tree_text(array $tree, string $dotKey): ?string {
    $cur = $tree;
    foreach (explode('.', $dotKey) as $part) {
        if (!is_array($cur) || !array_key_exists($part, $cur)) return null;
        $cur = $cur[$part];
    }
    require_once __DIR__ . '/../classes/Translator.php'; // isWord
    return Translator::isWord($cur) ? (string) $cur : null;
}

/**
 * Unset a single dot-notation key from translate/<lang>.json (best-effort), and every
 * group the removal leaves empty above it, so no empty group stays behind. The size
 * check, write by write: these run inside chains of helpers; a refusal leaves the file
 * as it is and is answered by the command (qs_small_write_refused).
 */
function translationUnsetKey(string $lang, string $dotKey): void {
    $file = PROJECT_PATH . '/translate/' . $lang . '.json';
    if (!file_exists($file)) return;
    $decoded = json_decode((string) @file_get_contents($file), true);
    if (!is_array($decoded)) return;
    if (!qs_translation_unset_tree_key($decoded, $dotKey)) return;
    require_once __DIR__ . '/quota.php';
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (!qs_small_write_guard($file, qs_json_size($decoded, $flags))) {
        return;
    }
    qs_json_write($file, $decoded, $flags, LOCK_EX);
}

/** Remove a nested key and the groups that its removal leaves empty. */
function qs_translation_unset_tree_key(array &$decoded, string $dotKey): bool {
    $parts = explode('.', $dotKey);
    $leaf  = array_pop($parts);
    $cur = &$decoded;
    foreach ($parts as $part) {
        if (!is_array($cur) || !isset($cur[$part]) || !is_array($cur[$part])) return false;
        $cur = &$cur[$part];
    }
    if (!array_key_exists($leaf, $cur)) return false;
    unset($cur[$leaf]);
    unset($cur);
    // The groups left empty, deepest first.
    for ($depth = count($parts); $depth > 0; $depth--) {
        $path = array_slice($parts, 0, $depth);
        $last = array_pop($path);
        $parent = &$decoded;
        foreach ($path as $part) {
            $parent = &$parent[$part];
        }
        if (is_array($parent[$last]) && $parent[$last] === []) {
            unset($parent[$last]);
            unset($parent);
            continue;
        }
        unset($parent);
        break;
    }
    return true;
}

/**
 * The word file a language's pages read, as the Translator picks it: default.json on a one-language project; on a
 * multilingual one the language's own file, or default.json when it has none.
 *
 * @return string a language code, or 'default'
 */
function qs_translation_shown_file(string $lang): string {
    require_once __DIR__ . '/projectLanguage.php';
    if (!qs_project_is_multilingual()) {
        return 'default';
    }
    return is_file(PROJECT_PATH . '/translate/' . $lang . '.json') ? $lang : 'default';
}

/**
 * The word a language's pages show at a key (qs_translation_shown_file()), or null when that file holds none. A
 * reader that offers a site's word in a language reads this, so it says what the page says.
 */
function qs_translation_shown_word(string $lang, string $dotKey): ?string {
    return translationGetKey(qs_translation_shown_file($lang), $dotKey);
}

/**
 * Whether any of the project's languages shows a word at a key (an empty word is none).
 */
function qs_translation_any_shown_word(string $dotKey): bool {
    require_once __DIR__ . '/projectLanguage.php';
    foreach (array_unique(qs_project_language_codes()) as $lang) {
        $word = qs_translation_shown_word((string) $lang, $dotKey);
        if ($word !== null && trim($word) !== '') {
            return true;
        }
    }
    return false;
}

/**
 * Remove one language's word at a key: from the language's file and, where the shared writer copies a write of that
 * language (every write on a one-language project, the default language's on a multilingual one), from default.json,
 * so the word the pages show goes too and the two files never part. Every other language's word stays.
 */
function qs_translation_remove_word(string $lang, string $dotKey): void {
    translationUnsetKey($lang, $dotKey);
    if (qs_translation_copies_to_default($lang)) {
        translationUnsetKey('default', $dotKey);
    }
}

// ---------------------------------------------------------------------------
// Which keys a site uses: one answer, by source.
// ---------------------------------------------------------------------------

/**
 * The translation keys a site uses, by source: THE answer every reader of a site's keys takes
 * (getTranslationKeys, getUnusedTranslationKeys, validateTranslations, analyzeTranslations, and deleteNode,
 * which removes a key only once this no longer finds it). A new place where a site names a key the engine
 * looks up joins this function, and the census of those places (MAINTAINING.md).
 *
 * It reads no word file: what a language holds is the caller's (qs_translation_keys_in_use()). Each key comes
 * with what it needs, the stronger winning where two places name it:
 *   required  needed in every language: a visitor sees it, and a missing word shows the missing marker
 *   optional  used where a language holds it, never missing where none does
 *
 * The sources, in this order (each name its own: a page routed `menu` is `page:menu`, never the menu's):
 *   page:<route>        each page by its route, nested and parameter routes included: its structure; its title,
 *                       page.titles.<route> (required; a special page with a structure has one too); its
 *                       description, page.descriptions.<route> (optional); its page events' call arguments
 *   menu, footer        the two layout structures
 *   component:<name>    each component as its file stands: the keys it writes itself and the options of its enums
 *                       that land in a text, all optional (a page that places it needs them, under that page)
 *   site:consent        the consent layer's banner and popup, once generated
 *   site:media          the key a Media picture's alt holds (required: Media's badge marks a language without it)
 *   site:api            an API's count sentences, zeroKey, oneKey and manyKey (required)
 *   site:link-previews  the site's name in a page's link-preview tags, site.name (optional)
 *   site:storage        the Storage registry's descriptions, storage.desc.<item> (optional)
 *   site:privacy        the Privacy registry's labels and purposes (optional)
 * A page, the menu, the footer, a component and the consent layer are answered whenever their file exists,
 * keys or none; a site: source only when it names a key.
 *
 * Where a structure names a key, the renderer's rule decides (JsonToHtmlRenderer, and JsonToPhpCompiler for a
 * build): a text node's text is a key unless it is empty, raw (__RAW__) or an unbound slot; a translated attribute
 * (TagRegistry::TRANSLATABLE_ATTRIBUTES) holds one when it has the key shape and is not raw; an event attribute's
 * call chain names one in each translatable argument (CallTransformer::transformSegments()): a keyword argument
 * is required, a positional one optional, as it falls back to its own text. A placed component is read as the
 * renderer draws it: its enums chosen, its data written into it (qs_resolve_component_placeholders()), the call's
 * params over its root's, a nested call followed up to QS_SITE_KEYS_COMPONENT_DEPTH calls and never into itself.
 *
 * @param string $projectPath the project's folder
 * @return array<string, array<string, string>> source => key => 'required' | 'optional'
 */
function qs_site_translation_keys(string $projectPath, ?bool &$complete = null): array {
    qs_site_keys_require();

    $projectPath = rtrim(str_replace('\\', '/', $projectPath), '/');
    $json = $projectPath . '/templates/model/json';
    $componentsDir = $json . '/components';
    $sources = [];
    $complete = true;
    $read = static function (string $path, bool $required = false) use (&$complete): ?array {
        if (!$required && !file_exists($path) && !is_link($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        $data = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($data)) {
            $complete = false;
            return null;
        }
        return $data;
    };

    // Pages: each structure file by its route, then every route's title and description.
    $pages = [];
    foreach (scanAllPageJsonFiles($projectPath) as $page) {
        $keys = [];
        qs_site_keys_walk($read($page['path'], true), $keys, $componentsDir, [], false);
        foreach ($pages[$page['route']] ?? [] as $key => $need) {
            qs_site_keys_add($keys, (string) $key, $need);
        }
        $pages[$page['route']] = $keys;
    }
    $routesFile = $projectPath . '/routes.php';
    $routes = file_exists($routesFile) ? (static function (string $f) { return @include $f; })($routesFile) : [];
    if (!is_array($routes)) $complete = false;
    $routes = is_array($routes) ? flattenRoutes($routes) : [];
    foreach ($routes as $route) {
        $pages[$route] = $pages[$route] ?? [];
        qs_site_keys_add($pages[$route], 'page.titles.' . $route, 'required');
        qs_site_keys_add($pages[$route], 'page.descriptions.' . $route, 'optional');
    }
    foreach (array_keys($pages) as $route) {
        if (in_array((string) $route, SPECIAL_PAGES, true)) {
            qs_site_keys_add($pages[$route], 'page.titles.' . $route, 'required');
        }
    }
    // Page events: each route's chains, joined per event as both page shells join them.
    $events = $read($projectPath . '/data/page-events.json');
    foreach (is_array($events) ? $events : [] as $route => $byEvent) {
        if (!is_array($byEvent)) {
            continue;
        }
        foreach (['onload', 'onresize', 'onscroll'] as $event) {
            if (!empty($byEvent[$event]) && is_array($byEvent[$event])) {
                $route = (string) $route;
                $pages[$route] = $pages[$route] ?? [];
                qs_site_keys_call_chain(implode('', array_filter($byEvent[$event], 'is_string')), $pages[$route], false);
            }
        }
    }
    ksort($pages, SORT_STRING);
    foreach ($pages as $route => $keys) {
        $sources['page:' . $route] = $keys;
    }

    // The two layout structures.
    foreach (['menu', 'footer'] as $layout) {
        if (file_exists("$json/$layout.json") || is_link("$json/$layout.json")) {
            $keys = [];
            qs_site_keys_walk($read("$json/$layout.json", true), $keys, $componentsDir, [], false);
            $sources[$layout] = $keys;
        }
    }

    // Each component as its file stands: what it writes itself, and each enum option written into it.
    $componentFiles = is_dir($componentsDir) ? glob($componentsDir . '/*.json', GLOB_ERR) : [];
    if ($componentFiles === false || (is_dir($componentsDir) && !is_readable($componentsDir))) {
        $complete = false;
        $componentFiles = [];
    }
    sort($componentFiles, SORT_STRING);
    foreach ($componentFiles as $file) {
        $name = basename($file, '.json');
        $template = $read($file, true);
        $keys = [];
        if (is_array($template)) {
            $enums = is_array($template['__enums__'] ?? null) ? $template['__enums__'] : [];
            unset($template['__enums__']);
            qs_site_keys_walk($template, $keys, $componentsDir, [$name], true);
            foreach ($enums as $variable => $enum) {
                if (!is_array($enum) || !is_array($enum['map'] ?? null)) {
                    continue;
                }
                foreach ($enum['map'] as $option) {
                    if (is_scalar($option)) {
                        qs_site_keys_walk(qs_bind_component_template($template, [(string) $variable => $option]), $keys, $componentsDir, [$name], true);
                    }
                }
            }
        }
        $sources['component:' . $name] = $keys;
    }

    // The consent layer, once generated.
    $consent = [];
    $generated = false;
    foreach (['consent-banner', 'consent-popup'] as $part) {
        if (file_exists("$json/$part.json") || is_link("$json/$part.json")) {
            $generated = true;
            qs_site_keys_walk($read("$json/$part.json", true), $consent, $componentsDir, [], false);
        }
    }
    if ($generated) {
        $sources['site:consent'] = $consent;
    }

    // The key each Media picture's alt holds (Media's own test of a key: QSMediaAlt.isKey()).
    $media = [];
    $metadata = $read($projectPath . '/data/assets_metadata.json');
    foreach (is_array($metadata) ? $metadata : [] as $entry) {
        $alt = is_array($entry) && is_string($entry['alt'] ?? null) ? trim($entry['alt']) : '';
        if (strpos($alt, '__RAW__') !== 0 && Translator::isAttributeKey($alt)) {
            qs_site_keys_add($media, $alt, 'required');
        }
    }

    // An API's count sentences: the keys qs_api_count_strings() hands a served page.
    $api = [];
    require_once __DIR__ . '/apiRegistry.php';
    foreach (qs_api_count_sentence_keys($read(qs_api_config_path($projectPath)) ?? []) as $place) {
        qs_site_keys_add($api, $place['key'], 'required');
    }

    // The registries' words: a registry owns them, as a reset keeps them (fresh-start's keep).
    require_once __DIR__ . '/storageHelpers.php';
    require_once __DIR__ . '/privacyHelpers.php';
    $storage = [];
    $storageRegistry = $read($projectPath . '/data/storage.json');
    foreach (is_array($storageRegistry['items'] ?? null) ? $storageRegistry['items'] : [] as $id => $item) {
        qs_site_keys_add($storage, storageDescKey((string) $id), 'optional');
    }
    $privacy = [];
    $privacyRegistry = $read($projectPath . '/data/privacy.json');
    foreach (is_array($privacyRegistry['collectedData'] ?? null) ? $privacyRegistry['collectedData'] : [] as $id) {
        if (is_string($id) && $id !== '') {
            qs_site_keys_add($privacy, privacyLabelKey($id), 'optional');
            qs_site_keys_add($privacy, privacyPurposeKey($id), 'optional');
        }
    }

    foreach ($privacyRegistry['hosts'] ?? [] as $host => $declaration) {
        if (($declaration['kind'] ?? null) === 'third-party') {
            qs_site_keys_add($privacy, privacyHostNameKey((string) $host), 'optional');
        }
    }

    foreach (['site:media' => $media, 'site:api' => $api, 'site:link-previews' => ['site.name' => 'optional'],
              'site:storage' => $storage, 'site:privacy' => $privacy] as $source => $keys) {
        if ($keys !== []) {
            $sources[$source] = $keys;
        }
    }
    return $sources;
}

/** How many component calls deep qs_site_translation_keys() follows a placement (qs_component_variables()' depth). */
define('QS_SITE_KEYS_COMPONENT_DEPTH', 10);

/** What the key walk reads beside this file: the component rule, the tag lists, the call chains. */
function qs_site_keys_require(): void {
    require_once __DIR__ . '/componentPolicy.php';
    require_once __DIR__ . '/../classes/TagRegistry.php';
    require_once __DIR__ . '/../classes/CallTransformer.php';
    require_once __DIR__ . '/../classes/Translator.php';   // isAttributeKey()
    require_once __DIR__ . '/runtimePlaceholders.php';     // qs_attribute_word_keys()
}

/**
 * The keys one node names, and its children's, by the rule qs_site_translation_keys() reads a structure with, in the
 * order the node names them: deleteNode's candidates. $asWritten: the node is in a component's file, where a value
 * still holding a slot names no key yet.
 *
 * @return string[]
 */
function qs_node_translation_keys(array $node, string $projectPath, bool $asWritten): array {
    qs_site_keys_require();
    $keys = [];
    qs_site_keys_walk($node, $keys, rtrim(str_replace('\\', '/', $projectPath), '/') . '/templates/model/json/components', [], $asWritten);
    return array_map('strval', array_keys($keys));
}

/** A key named in a source; required wins over optional. */
function qs_site_keys_add(array &$keys, string $key, string $need): void {
    if (!isset($keys[$key]) || $need === 'required') {
        $keys[$key] = $need;
    }
}

/**
 * The keys one node names, and its children's, as the renderer reads them (qs_site_translation_keys()). $asWritten:
 * a component's file as it stands, so every key is optional and a value still holding a slot is no key yet.
 *
 * @param mixed    $node  one node, or a structure stored as a list of nodes
 * @param string[] $stack the components the walk is inside of
 */
function qs_site_keys_walk($node, array &$keys, string $componentsDir, array $stack, bool $asWritten,
    array $rowEnums = []): void {
    if (!is_array($node)) {
        return;
    }
    if (array_is_list($node)) {
        foreach ($node as $child) {
            qs_site_keys_walk($child, $keys, $componentsDir, $stack, $asWritten, $rowEnums);
        }
        return;
    }
    $need = $asWritten ? 'optional' : 'required';
    $slotFree = static fn(string $v): bool => !$asWritten || qs_component_slot_names($v) === [];

    if (isset($node['component'])) {
        qs_site_keys_placed($node, $keys, $componentsDir, $stack, $asWritten, $rowEnums);
        return;
    }
    if (isset($node['textKey'])) {
        // renderTextNode(): empty draws nothing, __RAW__ is text, a lone unbound slot shows as written (qs_component_is_lone_slot()).
        $text = $node['textKey'];
        if (is_string($text) && isset($rowEnums[$text])) {
            foreach ($rowEnums[$text]['options'] as $option) {
                qs_site_keys_walk(['textKey' => (string) $option], $keys, $componentsDir, $stack, $asWritten);
            }
            return;
        }
        if (is_string($text) && !empty($text) && strpos($text, '__RAW__') !== 0
            && !qs_component_is_lone_slot($text) && $slotFree($text)) {
            qs_site_keys_add($keys, $text, $need);
        }
        return;
    }
    if (!isset($node['tag'])) {
        return;
    }
    $params = is_array($node['params'] ?? null) ? $node['params'] : [];
    foreach (TagRegistry::TRANSLATABLE_ATTRIBUTES as $attribute) {
        $value = $params[$attribute] ?? null;
        if (is_string($value) && strpos($value, '__RAW__') !== 0 && Translator::isAttributeKey($value)) {
            qs_site_keys_add($keys, $value, $need);
        }
    }
    foreach ($params as $name => $value) {
        if (is_string($value) && preg_match('/^on[a-z]+$/iD', (string) $name) === 1 && strpos($value, '{{call:') !== false) {
            qs_site_keys_call_chain($value, $keys, $asWritten);
        }
        // A word an attribute names, `{{word:KEY}}`: the page draws it in its language (qs_fill_placeholders()).
        if (is_string($value) && $slotFree($value)) {
            foreach (qs_attribute_word_keys($value) as $wordKey) {
                qs_site_keys_add($keys, $wordKey, $need);
            }
        }
    }
    if (isset($node['children']) && is_array($node['children'])) {
        foreach ($node['children'] as $child) {
            qs_site_keys_walk($child, $keys, $componentsDir, $stack, $asWritten, $rowEnums);
        }
    }
}

/** The keys a call chain's translatable arguments name: a keyword argument required, a positional one optional. */
function qs_site_keys_call_chain(string $chain, array &$keys, bool $asWritten): void {
    foreach (CallTransformer::transformSegments($chain) as $segment) {
        if (!is_array($segment) || !isset($segment['arg']) || !is_string($segment['arg'])) {
            continue;
        }
        if ($asWritten && qs_component_slot_names($segment['arg']) !== []) {
            continue;
        }
        qs_site_keys_add($keys, $segment['arg'], ($segment['keyword'] !== null && !$asWritten) ? 'required' : 'optional');
    }
}

/**
 * A placed component, read as the renderer draws it (renderNode()): its enums chosen, its data written into it, the
 * call's params over its root's, then walked; a reference that resolves to no file, a call of a component the walk
 * is inside of, or one deeper than QS_SITE_KEYS_COMPONENT_DEPTH names nothing.
 */
function qs_site_keys_placed(array $node, array &$keys, string $componentsDir, array $stack, bool $asWritten,
    array $rowEnums): void {
    $name = $node['component'];
    if (!is_string($name) || in_array($name, $stack, true) || count($stack) >= QS_SITE_KEYS_COMPONENT_DEPTH) {
        return;
    }
    $path = qs_resolve_component_path($name, $componentsDir);
    $template = $path !== null ? loadJsonStructure($path) : null;
    if (!is_array($template)) {
        return;
    }
    $data = is_array($node['data'] ?? null) ? $node['data'] : [];
    $enums = is_array($template['__enums__'] ?? null) ? $template['__enums__'] : [];
    unset($template['__enums__']);
    if ($enums !== []) {
        require_once __DIR__ . '/repeatPolicy.php';
        $data = qs_repeat_component_data($enums, $data, null, $rowEnums);
    }
    $template = qs_bind_component_template($template, $data);
    // The call's params over its root's, by the one merge both surfaces make (qs_component_call_params())
    $template = qs_component_call_params($template, $node['params'] ?? null);
    $stack[] = $name;
    qs_site_keys_walk($template, $keys, $componentsDir, $stack, $asWritten, $rowEnums);
}

/**
 * The keys a site's sources name, as one language or several make them used: every required key, and each optional
 * one a word tree holds (any of $trees). The readers' one step from qs_site_translation_keys() to their answers.
 *
 * @param array   $sites qs_site_translation_keys()'s answer
 * @param array[] $trees word trees, as their files decode
 * @return array{used: string[], required: string[], bySource: array<string, string[]>} used and required sorted;
 *         bySource each source's used keys, in its order
 */
function qs_translation_keys_in_use(array $sites, array $trees): array {
    $used = [];
    $required = [];
    $bySource = [];
    foreach ($sites as $source => $keys) {
        $bySource[$source] = [];
        foreach ($keys as $key => $need) {
            $key = (string) $key;
            $isUsed = $need === 'required';
            foreach ($isUsed ? [] : $trees as $tree) {
                if (is_array($tree) && qs_translation_tree_holds($tree, $key)) {
                    $isUsed = true;
                    break;
                }
            }
            if ($isUsed) {
                $bySource[$source][] = $key;
                $used[$key] = true;
            }
            if ($need === 'required') {
                $required[$key] = true;
            }
        }
    }
    $used = array_map('strval', array_keys($used));
    $required = array_map('strval', array_keys($required));
    sort($used, SORT_STRING);
    sort($required, SORT_STRING);
    return ['used' => $used, 'required' => $required, 'bySource' => $bySource];
}

/** Every key a site's sources name, whatever its need: what deleteNode must never remove. */
function qs_site_translation_keys_named(array $sites): array {
    $named = [];
    foreach ($sites as $keys) {
        foreach ($keys as $key => $need) {
            $named[(string) $key] = true;
        }
    }
    return $named;
}

/** Whether a word tree holds a key as a word (a leaf, empty or not), not as a group. */
function qs_translation_tree_holds(array $tree, string $key): bool {
    $current = $tree;
    foreach (explode('.', $key) as $segment) {
        if (!is_array($current) || !array_key_exists($segment, $current)) {
            return false;
        }
        $current = $current[$segment];
    }
    return !is_array($current);
}

/** Whether a word tree gives a key a word a page shows: one that is not empty (Translator::lookup()'s rule). */
function qs_translation_tree_has_word(array $tree, string $key): bool {
    require_once __DIR__ . '/../classes/Translator.php'; // isWord
    $current = $tree;
    foreach (explode('.', $key) as $segment) {
        if (!is_array($current) || !isset($current[$segment])) {
            return false;
        }
        $current = $current[$segment];
    }
    return Translator::isWord($current) && (string) $current !== '';
}

/** Every key a word tree holds as a word, in dot notation (`{"menu": {"home": "Home"}}` → `menu.home`). */
function qs_translation_tree_keys(array $tree, string $prefix = ''): array {
    $keys = [];
    foreach ($tree as $key => $value) {
        $full = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        if (is_array($value)) {
            $keys = array_merge($keys, qs_translation_tree_keys($value, $full));
        } else {
            $keys[] = $full;
        }
    }
    return $keys;
}

/**
 * The words each language's pages read, by language (Translator::loadTranslations()'s rule): on a multilingual
 * project each language's file, default.json for one that has none; otherwise default.json alone, as `default`.
 * The current project's languages; a file that does not read is left out.
 *
 * @return array<string, array>
 */
function qs_translation_trees_read(string $projectPath): array {
    require_once __DIR__ . '/projectLanguage.php';
    $dir = rtrim(str_replace('\\', '/', $projectPath), '/') . '/translate/';
    $files = [];
    if (qs_project_is_multilingual()) {
        foreach (qs_project_language_codes() as $lang) {
            $files[$lang] = is_file($dir . $lang . '.json') ? $dir . $lang . '.json' : $dir . 'default.json';
        }
    } else {
        $files['default'] = $dir . 'default.json';
    }
    $trees = [];
    foreach ($files as $lang => $file) {
        $tree = qs_translation_file_tree($file);
        if ($tree !== null) {
            $trees[$lang] = $tree;
        }
    }
    return $trees;
}

/** A project's word file as a tree: [] when absent, null when it is not a JSON object. */
function qs_translation_file_tree(string $file): ?array {
    if (!is_file($file)) {
        return [];
    }
    $decoded = json_decode((string) @file_get_contents($file), true);
    return is_array($decoded) ? $decoded : null;
}

} // end if (!function_exists('convertDotNotationToNested'))
