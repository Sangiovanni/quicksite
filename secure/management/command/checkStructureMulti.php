<?php
/**
 * checkStructureMulti - Audit structures for multilingual-specific content
 * 
 * @method GET
 * @url /management/checkStructureMulti
 * @auth required
 * @permission content.read
 * 
 * Scans all JSON structures (pages, menu, footer, components) for patterns
 * that would break on a one-language site, such as lang= in href attributes.
 *
 * Use this before removing a site's languages down to one with deleteLang: the
 * site then has one language, and its addresses lose their language segment.
 * The admin panel's Translations page reads it as it stands, to name the site's
 * own links that will break in the question it asks before such a removal.
 */

require_once SECURE_FOLDER_PATH . '/src/classes/ApiResponse.php';
require_once SECURE_FOLDER_PATH . '/src/functions/utilsManagement.php';

/**
 * Recursively scan a structure for lang-specific patterns
 */
function scanForLangPatterns_check(array $structure, string $source, array $languages, string $path = ''): array {
    $findings = [];
    
    foreach ($structure as $key => $value) {
        $currentPath = $path !== '' ? "{$path}.{$key}" : (string)$key;
        
        if (is_array($value)) {
            // Recurse into nested structures
            $findings = array_merge($findings, scanForLangPatterns_check($value, $source, $languages, $currentPath));
        } elseif (is_string($value)) {
            $sample = strlen($value) > 100 ? substr($value, 0, 100) . '...' : $value;
            $finding = ['source' => $source, 'path' => $currentPath, 'value' => $sample];
            if (preg_match('~^/([^/?#]+)/?~', $value, $segment) && in_array($segment[1], $languages, true)) {
                $findings[] = $finding + ['pattern' => 'potential /XX/ language path segment', 'match' => $segment[0]];
            }

            // Match the full placeholder or query marker before the bare parameter.
            $code = '[a-z]{2,3}(?:-[a-z0-9]+)*';
            $patterns = [
                'placeholder' => '{{__current_page;lang=XX}} placeholder',
                'queryStart' => '?lang= query parameter',
                'queryNext' => '&lang= query parameter',
                'bare' => 'lang= parameter',
            ];
            $pattern = '~(?<placeholder>\{\{__current_page;lang=' . $code . '\}\})'
                . '|(?:(?<queryStart>\?)|(?<queryNext>&)|(?<bare>(?<![a-z0-9_-])))lang=' . $code . '(?![a-z0-9_-])~i';
            preg_match_all($pattern, $value, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($matches as $match) {
                foreach ($patterns as $kind => $description) {
                    if ($match[$kind] !== null) {
                        $findings[] = $finding + ['pattern' => $description, 'match' => $match[0]];
                        break;
                    }
                }
            }
        }
    }
    
    return $findings;
}

/**
 * Scan a JSON file for lang patterns
 */
function scanJsonFile_check(string $filePath, string $sourceName, array $languages): array {
    if (!file_exists($filePath)) {
        return [];
    }
    
    $content = file_get_contents($filePath);
    $structure = json_decode($content, true);
    
    if (!is_array($structure)) {
        return [];
    }
    
    return scanForLangPatterns_check($structure, $sourceName, $languages);
}

/**
 * Command function for internal execution via CommandRunner
 * 
 * @param array $params Body parameters (unused for this command)
 * @param array $urlParams URL segments (unused for this command)
 * @return ApiResponse
 */
function __command_checkStructureMulti(array $params = [], array $urlParams = []): ApiResponse {
    $allFindings = [];
    $scannedFiles = [];
    $languages = qs_project_language_codes();

    // Scan pages: each lives in a folder of its own, nested and parameter routes included.
    $pages = scanAllPageJsonFiles();
    usort($pages, static fn($a, $b) => strcmp($a['route'], $b['route']));
    foreach ($pages as $page) {
        $findings = scanJsonFile_check($page['path'], "page:{$page['route']}", $languages);
        $allFindings = array_merge($allFindings, $findings);
        $scannedFiles['pages'][] = $page['route'];
    }

    // Scan menu
    $menuPath = PROJECT_PATH . '/templates/model/json/menu.json';
    if (file_exists($menuPath)) {
        $findings = scanJsonFile_check($menuPath, 'menu', $languages);
        $allFindings = array_merge($allFindings, $findings);
        $scannedFiles['menu'] = true;
    }

    // Scan footer
    $footerPath = PROJECT_PATH . '/templates/model/json/footer.json';
    if (file_exists($footerPath)) {
        $findings = scanJsonFile_check($footerPath, 'footer', $languages);
        $allFindings = array_merge($allFindings, $findings);
        $scannedFiles['footer'] = true;
    }

    // Scan components
    $componentsDir = PROJECT_PATH . '/templates/model/json/components';
    if (is_dir($componentsDir)) {
        $componentFiles = glob($componentsDir . '/*.json');
        foreach ($componentFiles as $componentFile) {
            $componentName = basename($componentFile, '.json');
            $findings = scanJsonFile_check($componentFile, "component:{$componentName}", $languages);
            $allFindings = array_merge($allFindings, $findings);
            $scannedFiles['components'][] = $componentName;
        }
    }

    // Group findings by source
    $groupedFindings = [];
    foreach ($allFindings as $finding) {
        $source = $finding['source'];
        if (!isset($groupedFindings[$source])) {
            $groupedFindings[$source] = [];
        }
        $groupedFindings[$source][] = [
            'path' => $finding['path'],
            'pattern' => $finding['pattern'],
            'match' => $finding['match'],
            'value' => $finding['value']
        ];
    }

    // Determine status
    $totalFindings = count($allFindings);
    $status = $totalFindings === 0 ? 'clean' : 'has_multilingual_content';
    $message = $totalFindings === 0 
        ? 'No multilingual-specific content found. Safe to remove the languages down to one.'
        : "Found {$totalFindings} multilingual-specific pattern(s). Review before removing the languages down to one.";

    return ApiResponse::create(200, 'operation.success')
        ->withMessage($message)
        ->withData([
            'status' => $status,
            'total_findings' => $totalFindings,
            'findings_by_source' => $groupedFindings,
            'affected_sources' => array_keys($groupedFindings),
            'scanned' => $scannedFiles,
            'recommendation' => $totalFindings > 0 
                ? 'Remove or update lang-specific content before removing the languages down to one with deleteLang, or these links may break.'
                : 'You can safely remove the languages down to one with deleteLang.'
        ]);
}

// Execute via HTTP (only when not called internally)
if (!defined('COMMAND_INTERNAL_CALL')) {
    __command_checkStructureMulti()->send();
}
