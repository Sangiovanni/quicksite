<?php
require_once __DIR__ . '/utilsManagement.php'; // qs_json_write
require_once __DIR__ . '/userInterface.php';
/**
 * Snippet Management Functions
 *
 * Helper functions for managing snippets (core, personal, and project-specific).
 * Snippets are pre-built content structures users can insert into pages.
 *
 * Three-tier snippet scope:
 *   Core     = shipped, read-only (secure/snippets/core/)
 *   Personal = user-created, shared across THAT USER'S projects
 *              (secure/snippets/custom/<the user's folder>/, getPersonalSnippetsPath())
 *   Project  = user-created, project-only (secure/projects/{proj}/snippets/)
 *
 * The middle tier is per-USER, which is what "available to all projects" means:
 * all of MINE. A shared folder with no owner in the path would be reachable from
 * ANY project marker while every other write in the same commands is
 * marker-bound: a member of project B, sharing no project with A, could list,
 * read, insert and delete a snippet a member of A wrote.
 */

/**
 * The snippet categories, id => display name: the folder a snippet is saved in and the group a
 * list shows it under. The one list every place that offers, checks or walks a category reads:
 * createSnippet's check, the listing and the lookup below, listSnippets' names, and the panel's
 * two dropdowns (the editor's "Save as snippet" and the Command page). A category is one of these;
 * there is no way to create another.
 */
const SNIPPET_CATEGORIES = [
    'nav'     => 'Navigation',
    'forms'   => 'Forms',
    'cards'   => 'Cards',
    'layouts' => 'Layouts',
    'content' => 'Content',
    'lists'   => 'Lists',
    'other'   => 'Other',
];

/** The category a snippet takes when none is given. */
const SNIPPET_DEFAULT_CATEGORY = 'other';

/** The category ids, in display order. */
function qs_snippet_categories(): array {
    return array_keys(SNIPPET_CATEGORIES);
}

/**
 * Why $category cannot be a snippet's category, as the refusal to send, or null when it can:
 * 400 validation.invalid_value, naming the categories there are.
 *
 * @param mixed $category the category as received
 */
function qs_snippet_category_refusal($category): ?ApiResponse {
    if (is_string($category) && isset(SNIPPET_CATEGORIES[$category])) {
        return null;
    }
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    $allowed = qs_snippet_categories();
    return ApiResponse::create(400, 'validation.invalid_value')
        ->withMessage('Unknown snippet category. Use one of: ' . implode(', ', $allowed))
        ->withErrors([['field' => 'category', 'value' => is_scalar($category) ? (string) $category : gettype($category), 'allowed' => $allowed]]);
}

/** Is this a snippet's id: a letter, then letters, digits, hyphens and underscores? It is the name of the snippet's file. */
function qs_is_snippet_id($id): bool {
    return is_string($id) && preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*$/D', $id) === 1;
}

/**
 * Get path to core snippets directory
 * 
 * @return string Path to core snippets directory
 */
function getCoreSnippetsPath(): string {
    return SECURE_FOLDER_PATH . '/snippets/core';
}

/**
 * Root of the personal-snippet tier. Holds one directory per user; it is NEVER
 * a read or write target itself.
 *
 * @return string Path to the custom snippets root
 */
function getCustomSnippetsRoot(): string {
    return SECURE_FOLDER_PATH . '/snippets/custom';
}

/**
 * Path to ONE user's personal snippet directory.
 *
 * The folder is named by the SHA-256 of the user id, 64 hexadecimal
 * characters, as the shipped example names a person's own file: a user id is
 * any text the user interface answers, up to 255 characters, and no path is
 * built from it. Two ids never share a folder.
 *
 * An agent that calls for a person (qs_caller_agent()) has none: their library
 * is outside every project and read from all of them, so what an agent limited
 * to one project wrote there would reach the others. A user id handed in is
 * looked at as it is, whoever calls: it is how the engine measures or removes
 * what it keeps of somebody.
 *
 * @param string|null $userId Defaults to the authenticated caller.
 * @return string|null null when there is no caller to attribute the snippets to,
 *                     when an agent calls, or when the id is not a user id. Callers
 *                     treat null as "this tier does not exist for you" and skip it.
 */
function getPersonalSnippetsPath(?string $userId = null): ?string {
    if ($userId === null) {
        if (qs_caller_agent() !== null) {
            return null;
        }
        $userId = qs_caller_id();
    }
    if (!\QuickSite\People::isUserId($userId)) {
        return null;
    }

    return getCustomSnippetsRoot() . '/' . hash('sha256', $userId);
}

/**
 * Hold the caller's own snippets, from the look for an ID to the file that takes it. They belong to no project, so no
 * project's lock orders two that somebody makes at the same moment from two of theirs. Held while the handle is kept,
 * a few milliseconds; the lock's file is in their folder and goes with it. Asked for once the project is held, and
 * waited for QS_PERSONAL_SNIPPETS_WAIT seconds at most (projectLock.php).
 *
 * @return resource|null null when it can't be made or locked, or somebody else kept it
 */
function qs_personal_snippets_hold(): mixed
{
    $folder = getPersonalSnippetsPath();
    if ($folder === null || (!is_dir($folder) && !@mkdir($folder, 0755, true) && !is_dir($folder)) || is_link($folder . '/.lock')) {
        return null;
    }
    require_once __DIR__ . '/projectLock.php';
    $lock = @fopen($folder . '/.lock', 'c');
    $until = hrtime(true) + QS_PERSONAL_SNIPPETS_WAIT * 1_000_000_000;
    while ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB, $others)) {
        if (!$others || hrtime(true) > $until) {
            return null;
        }
        usleep(random_int(2000, 8000));
    }
    return $lock === false ? null : $lock;
}

/**
 * The refusal of a command whose answer hangs on the caller's own snippets, when their folder cannot be
 * searched: one of them would be "not found", a list would be without them, and a second one could be made
 * under an id one of them has. Null when it can be, when nobody has a library here, and on Windows, where
 * the log alone says it.
 */
function qs_personal_snippets_refusal(): ?ApiResponse {
    $path = getPersonalSnippetsPath();
    if ($path === null || qs_personal_snippets_open($path)) {
        return null;
    }
    require_once __DIR__ . '/dataFolders.php';
    return qs_data_folders_refusal(['snippets/custom']);
}

/**
 * The refusal of a snippet an agent would save in the library of the person it calls for, which is theirs alone; null when a person calls.
 */
function qs_personal_snippets_agent_refusal(string $command): ?ApiResponse {
    if (qs_caller_agent() === null) {
        return null;
    }
    require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
    return ApiResponse::create(403, 'auth.forbidden')
        ->withMessage('A person\'s own snippets are theirs alone, and no agent saves one there: save it in the project, with scope project.')
        ->withData(['command' => $command]);
}

/** Whether a person's own snippets can be searched, their folder's path given: one that is not there yet can, while the folder above it is open. */
function qs_personal_snippets_open(string $path): bool {
    require_once __DIR__ . '/dataFolders.php';
    return qs_data_folder_is_open(substr($path, strlen(SECURE_FOLDER_PATH) + 1), false) && (!is_dir($path) || is_readable($path));
}

/**
 * Get path to project snippets directory
 * 
 * @param string $projectName Project name
 * @return string Path to project snippets directory
 */
function getProjectSnippetsPath(string $projectName): string {
    return SECURE_FOLDER_PATH . '/projects/' . $projectName . '/snippets';
}

/**
 * Ensure project snippets directory exists
 * 
 * @param string $projectName Project name
 * @return bool True if directory exists or was created
 */
function ensureProjectSnippetsDir(string $projectName): bool {
    $path = getProjectSnippetsPath($projectName);
    if (!is_dir($path)) {
        return mkdir($path, 0755, true);
    }
    return true;
}

/**
 * List all snippets from a directory (single level or with categories)
 * 
 * @param string $basePath Base path to search
 * @param string $source Source identifier: "core", "personal", or "project"
 * @return array List of snippets with metadata
 */
function listSnippetsFromPath(string $basePath, string $source = 'core'): array {
    $snippets = [];
    
    if (!is_dir($basePath)) {
        return $snippets;
    }
    
    // Check for category subdirectories
    $categories = qs_snippet_categories();
    $hasCategories = false;
    
    foreach ($categories as $category) {
        if (is_dir($basePath . '/' . $category)) {
            $hasCategories = true;
            break;
        }
    }
    
    if ($hasCategories) {
        // Scan category subdirectories
        foreach ($categories as $category) {
            $categoryPath = $basePath . '/' . $category;
            if (is_dir($categoryPath)) {
                $files = glob($categoryPath . '/*.json');
                foreach ($files as $file) {
                    $snippet = loadSnippetFile($file, $source);
                    if ($snippet !== null) {
                        $snippets[] = $snippet;
                    }
                }
            }
        }
        
        // Also check for any other directories (user-created categories)
        $dirs = glob($basePath . '/*', GLOB_ONLYDIR);
        foreach ($dirs as $dir) {
            $dirName = basename($dir);
            if (!in_array($dirName, $categories)) {
                $files = glob($dir . '/*.json');
                foreach ($files as $file) {
                    $snippet = loadSnippetFile($file, $source);
                    if ($snippet !== null) {
                        $snippets[] = $snippet;
                    }
                }
            }
        }
    }
    
    // Also check root level (for flat structure)
    $rootFiles = glob($basePath . '/*.json');
    foreach ($rootFiles as $file) {
        $snippet = loadSnippetFile($file, $source);
        if ($snippet !== null) {
            $snippets[] = $snippet;
        }
    }
    
    return $snippets;
}

/**
 * Load a single snippet file and return metadata
 * 
 * @param string $filePath Path to snippet JSON file
 * @param string $source Source identifier: "core", "personal", or "project"
 * @return array|null Snippet metadata or null if invalid
 */
function loadSnippetFile(string $filePath, string $source = 'core'): ?array {
    if (!file_exists($filePath)) {
        return null;
    }
    
    $content = file_get_contents($filePath);
    $data = json_decode($content, true);
    
    if (!is_array($data) || !isset($data['id']) || !isset($data['name'])) {
        return null;
    }
    
    // Build snippet metadata (don't include full structure in list)
    return [
        'id' => $data['id'],
        'name' => $data['name'],
        'category' => $data['category'] ?? 'other',
        'description' => $data['description'] ?? '',
        'source' => $source,
        'hasTranslations' => isset($data['translations']) && !empty($data['translations']),
        'hasCss' => isset($data['css']) && !empty($data['css']),
        'file' => basename($filePath)
    ];
}

/**
 * Get full snippet data by ID
 * Searches: project → personal (caller's own) → core (most specific first)
 *
 * @param string $snippetId Snippet ID
 * @param string|null $projectName Project name. null = search personal + core only.
 *                    There is no installation-wide project to fall back to: guessing
 *                    one would let a caller authorized on project A read project B's
 *                    snippets. All four callers pass the marker project explicitly.
 * @return array|null Full snippet data or null if not found
 */
function getSnippetById(string $snippetId, ?string $projectName = null): ?array {
    // 1. Check project snippets first
    if ($projectName) {
        $projectSnippetsPath = getProjectSnippetsPath($projectName);
        $snippet = findSnippetInPath($snippetId, $projectSnippetsPath, 'project');
        if ($snippet !== null) {
            return $snippet;
        }
    }

    // 2. Check the CALLER'S OWN personal snippets — never another user's.
    $personalPath = getPersonalSnippetsPath();
    if ($personalPath !== null) {
        $snippet = findSnippetInPath($snippetId, $personalPath, 'personal');
        if ($snippet !== null) {
            return $snippet;
        }
    }

    // 3. Check core snippets
    $coreSnippetsPath = getCoreSnippetsPath();
    return findSnippetInPath($snippetId, $coreSnippetsPath, 'core');
}

/**
 * Find snippet by ID in a directory (searches categories)
 * 
 * @param string $snippetId Snippet ID to find
 * @param string $basePath Base path to search
 * @param string $source Source identifier: "core", "personal", or "project"
 * @return array|null Full snippet data or null if not found
 */
function findSnippetInPath(string $snippetId, string $basePath, string $source = 'core'): ?array {
    if (!is_dir($basePath)) {
        return null;
    }
    
    // Search in category subdirectories
    $categories = qs_snippet_categories();
    foreach ($categories as $category) {
        $categoryPath = $basePath . '/' . $category;
        if (is_dir($categoryPath)) {
            $files = glob($categoryPath . '/*.json');
            foreach ($files as $file) {
                $snippet = loadFullSnippet($file, $snippetId, $source);
                if ($snippet !== null) {
                    return $snippet;
                }
            }
        }
    }
    
    // Check other directories
    $dirs = glob($basePath . '/*', GLOB_ONLYDIR);
    foreach ($dirs as $dir) {
        $dirName = basename($dir);
        if (!in_array($dirName, $categories)) {
            $files = glob($dir . '/*.json');
            foreach ($files as $file) {
                $snippet = loadFullSnippet($file, $snippetId, $source);
                if ($snippet !== null) {
                    return $snippet;
                }
            }
        }
    }
    
    // Check root level
    $rootFiles = glob($basePath . '/*.json');
    foreach ($rootFiles as $file) {
        $snippet = loadFullSnippet($file, $snippetId, $source);
        if ($snippet !== null) {
            return $snippet;
        }
    }
    
    return null;
}

/**
 * Load full snippet data if ID matches
 * 
 * @param string $filePath Path to snippet file
 * @param string $snippetId ID to match
 * @param string $source Source identifier: "core", "personal", or "project"
 * @return array|null Full snippet data or null if ID doesn't match
 */
function loadFullSnippet(string $filePath, string $snippetId, string $source = 'core'): ?array {
    $content = file_get_contents($filePath);
    $data = json_decode($content, true);
    
    if (!is_array($data) || !isset($data['id'])) {
        return null;
    }
    
    if ($data['id'] !== $snippetId) {
        return null;
    }
    
    // The tier the snippet came from
    $data['source'] = $source;
    $data['_filePath'] = $filePath;
    
    return $data;
}

/**
 * Extract CSS selectors and matching CSS rules from a snippet structure
 * 
 * Scans the structure tree for all classes and IDs via the shared
 * extractCssSelectorsFromStructure() helper, then queries the project stylesheet.
 * Tags are intentionally excluded — they match too broadly and pull in
 * unrelated rules (e.g. a bare `p` tag would match `.feature-card p`).
 * 
 * @param array $structure Snippet structure (single node or array of nodes)
 * @param string $projectName Project name (for stylesheet path)
 * @return array ['selectors' => ['classes' => [...], 'ids' => [...]], 'css' => string]
 */
function extractSnippetCss(array $structure, string $projectName): array {
    require_once SECURE_FOLDER_PATH . '/src/classes/CssParser.php';
    require_once SECURE_FOLDER_PATH . '/src/functions/utilsStyleManagement.php'; // extractCssSelectorsFromStructure
    require_once SECURE_FOLDER_PATH . '/src/functions/componentPolicy.php';      // qs_resolve_component_path

    // Normalize: extractCssSelectorsFromStructure expects an array of nodes
    $nodes = isset($structure['tag']) || isset($structure['component']) || isset($structure['textKey'])
        ? [$structure]
        : $structure;

    // Components resolve from the project this snippet belongs to — the same
    // $projectName the stylesheet lookup below uses, so both halves of the
    // extraction describe one project.
    $componentsDir = SECURE_FOLDER_PATH . '/projects/' . $projectName . '/templates/model/json/components';

    $components = [];
    $allSelectors = extractCssSelectorsFromStructure($nodes, $componentsDir, $components);

    // Only keep classes and IDs for snippet CSS — tags are too broad
    $selectors = [
        'classes' => $allSelectors['classes'] ?? [],
        'ids' => $allSelectors['ids'] ?? [],
    ];

    // Load CSS from live public stylesheet first (source of truth),
    // then fallback to project copy if live file is unavailable.
    $liveStylesheetPath = PUBLIC_CONTENT_PATH . '/style/style.css';
    $projectStylesheetPath = SECURE_FOLDER_PATH . '/projects/' . $projectName . '/public/style/style.css';

    if (file_exists($liveStylesheetPath)) {
        $stylesheetPath = $liveStylesheetPath;
    } else if (file_exists($projectStylesheetPath)) {
        $stylesheetPath = $projectStylesheetPath;
    } else {
        return ['selectors' => $selectors, 'css' => ''];
    }

    $cssContent = file_get_contents($stylesheetPath);
    if (!$cssContent) {
        return ['selectors' => $selectors, 'css' => ''];
    }

    $parser = new CssParser($cssContent);
    $extracted = $parser->getCssForSelectors(
        $selectors['classes'],
        $selectors['ids'],
        [] // No tags — intentionally excluded
    );

    $css = $parser->formatExtractedCss($extracted);

    return ['selectors' => $selectors, 'css' => $css];
}

/**
 * Save a new snippet to the appropriate directory based on scope. The caller has looked for its ID, and holds what
 * keeps another from taking it in the project. A personal save checks again with the library held.
 * 
 * @param array $snippetData Snippet data to save
 * @param string $projectName Project name
 * @param string $scope Save scope: "project" (default) or "personal"
 * @return array ['success' => bool, 'path' => string, 'error' => string|null], with 'refused' for quota or 'refusal' for a personal library conflict or lock failure
 */
function saveProjectSnippet(array $snippetData, string $projectName, string $scope = 'project'): array {
    $category = $snippetData['category'] ?? 'other';
    $snippetId = $snippetData['id'] ?? null;

    if (!$snippetId) {
        return ['success' => false, 'path' => '', 'error' => 'Snippet ID is required'];
    }

    // The folder and the file are made from these two, whoever calls: neither is written unless it is one QuickSite gives.
    if (qs_snippet_category_refusal($category) !== null || !qs_is_snippet_id($snippetId)) {
        return ['success' => false, 'path' => '', 'error' => 'A snippet is saved under one of the snippet categories and an ID of letters, digits, hyphens and underscores'];
    }

    // Determine base path based on scope
    if ($scope === 'personal') {
        $basePath = getPersonalSnippetsPath();
        if ($basePath === null) {
            return ['success' => false, 'path' => '', 'error' => 'This caller has no personal snippets'];
        }
    } else {
        $basePath = getProjectSnippetsPath($projectName);
    }
    
    // Remove internal flags
    unset($snippetData['source']);
    unset($snippetData['_filePath']);

    $categoryPath = $basePath . '/' . $category;
    $filePath = $categoryPath . '/' . $snippetId . '.json';

    // The size check (qs_small_write_guard): the snippet cap, and growth while
    // whoever is charged — the caller, for a personal snippet — is over their total. A refusal
    // is answered by the command (qs_small_write_refused).
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE;
    require_once __DIR__ . '/quota.php';
    if (!qs_small_write_guard($filePath, qs_json_size($snippetData, $flags))) {
        return ['success' => false, 'path' => '', 'error' => 'refused', 'refused' => true];
    }

    if ($scope === 'personal') {
        // The lock lives in the library. Take it only once the write fits, then check the ID again:
        // the same person can save it from another project between the first search and the lock.
        $library = qs_personal_snippets_hold();
        if ($library === null) {
            $refusal = ApiResponse::create(500, 'server.lock_failed')
                ->withMessage('The server could not hold your personal snippets for the change, so it was not made: nothing was changed.');
        } elseif (findSnippetInPath($snippetId, $basePath, $scope) !== null) {
            $refusal = ApiResponse::create(409, 'snippets.already_exists')
                ->withMessage('A snippet with this ID already exists in your personal snippets');
        }
        if (isset($refusal)) {
            return ['success' => false, 'path' => '', 'error' => 'refused', 'refusal' => $refusal];
        }
    } elseif (!ensureProjectSnippetsDir($projectName)) {
        return ['success' => false, 'path' => '', 'error' => 'Failed to create snippets directory'];
    }

    // Create category directory if needed
    if (!is_dir($categoryPath)) {
        mkdir($categoryPath, 0755, true);
    }

    if (!qs_json_write($filePath, $snippetData, $flags)) {
        return ['success' => false, 'path' => '', 'error' => 'Failed to write snippet file'];
    }
    
    return ['success' => true, 'path' => $filePath, 'error' => null];
}

/**
 * Delete snippet by ID from the project or the caller's personal library
 * 
 * @param string $snippetId Snippet ID
 * @param string $projectName Project name
 * @return array ['success' => bool, 'error' => string|null, 'source' => string|null]
 */
function deleteProjectSnippet(string $snippetId, string $projectName): array {
    $snippet = getSnippetById($snippetId, $projectName);
    if (($snippet['source'] ?? null) === 'core') {
        return ['success' => false, 'error' => 'Core snippets are read-only', 'source' => 'core'];
    }

    if ($snippet === null) {
        // An agent has no library of its own to have looked in.
        return ['success' => false, 'error' => 'Snippet not found in the project' . (qs_caller_agent() === null ? ' or in your personal snippets' : ''), 'source' => null];
    }
    
    $filePath = $snippet['_filePath'] ?? null;
    
    if (!$filePath || !file_exists($filePath)) {
        return ['success' => false, 'error' => 'Snippet file not found', 'source' => null];
    }
    
    if (!unlink($filePath)) {
        return ['success' => false, 'error' => 'Failed to delete snippet file', 'source' => $snippet['source'] ?? 'project'];
    }
    if (($snippet['source'] ?? null) === 'personal') {
        // What the person holds outside every project is told as the request ends.
        require_once __DIR__ . '/spaceUsage.php';
        qs_space_person_changed((string) qs_caller_id());
    }
    
    return ['success' => true, 'error' => null, 'source' => $snippet['source'] ?? 'project'];
}
