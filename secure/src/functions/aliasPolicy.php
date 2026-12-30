<?php
/**
 * What an alias may be: the one rule, asked by createAlias for a new one, by the import for those an archive brings, and, the
 * other way round, by what makes a page.
 *
 * An alias is an address of the site that shows a page under another name, or sends there. It is looked for before the
 * pages are (aliasRouting.php), so one that is a page's own address hides that page.
 */

require_once __DIR__ . '/../classes/RegexPatterns.php';
require_once __DIR__ . '/projectLanguage.php';
require_once __DIR__ . '/utilsManagement.php'; // routeExists, SPECIAL_PAGES

/** The first parts of an address that are the installation's own. */
const QS_ALIAS_RESERVED = ['management', 'assets', 'build', 'init', 'api'];

/** The ways an alias leads to its page: it sends the browser there, or shows the page where it is. */
const QS_ALIAS_TYPES = ['redirect', 'internal'];

/** An alias's address, or its target's, as it is stored: one slash before it, none after. */
function qs_alias_path(string $path): string
{
    return '/' . trim($path, '/');
}

/**
 * An alias's target, as it is stored. The site's first address, '/', is stored as the page it shows, '/home': an alias
 * leads to a page by the page's name, and '/' holds none. Whatever is asked of a target (is it there, is it the alias
 * itself) is asked of this.
 */
function qs_alias_target(string $target): string
{
    $target = qs_alias_path($target);
    return $target === '/' ? '/home' : $target;
}

/**
 * The alias that has the address of a page about to be made, or of a parent made on the way, with that page; null when none
 * has. Such a page would never be shown, and an import refuses a project that holds one. Asked by whatever makes a page:
 * addRoute, and the pages QuickSite generates (policyPlanGeneration()).
 *
 * @param list<string> $segments the page's address, part by part
 * @param array        $routes   the project's routes, as routes.php holds them
 * @return array{page: string, alias: string, message: string}|null
 */
function qs_alias_in_the_way(array $segments, array $routes): ?array
{
    $file = PROJECT_PATH . '/data/aliases.json';
    $aliases = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
    foreach (array_keys($segments) as $depth) {
        $page = implode('/', array_slice($segments, 0, $depth + 1));
        $alias = qs_alias_path($page);
        if (isset($aliases[$alias]) && !routeExists($page, $routes)) {
            return ['page' => $page, 'alias' => $alias,
                    'message' => "The page '$page' cannot be made: the alias '$alias' has its address, and would hide it. Delete the alias first (deleteAlias), or choose another address."];
        }
    }
    return null;
}

/**
 * Why this address is refused, or null when allowed. Stored aliases keep their address even if the router skips it. $alias as it is stored (qs_alias_path()).
 *
 * @param array $routes the project's routes, as routes.php holds them
 * @return array{status: int, code: string, message: string, errors?: list<array>}|null
 */
function qs_alias_name_problem(string $alias, array $routes, bool $stored = false): ?array
{
    if (!RegexPatterns::match('url_alias', $alias)) {
        return ['status' => 400, 'code' => 'api.error.invalid_parameter',
                'message' => 'Invalid alias format. Use alphanumeric characters, dashes, underscores, and slashes only',
                'errors' => [RegexPatterns::validationError('url_alias', 'alias', $alias)]];
    }
    $route = trim($alias, '/');
    if ($route === '') {
        return ['status' => 409, 'code' => 'api.error.conflict',
                'message' => "Alias '/' is the site's first address, which shows the first page: no alias is looked for there"];
    }
    if (routeExists($route, $routes) || in_array($route, SPECIAL_PAGES, true)) {
        return ['status' => 409, 'code' => 'api.error.conflict',
                'message' => "Alias '$alias' is the address of the page '$route', which it would hide"];
    }
    if (!$stored && str_contains($route, '//')) {
        return ['status' => 400, 'code' => 'api.error.invalid_parameter',
                'message' => "Alias '$alias' contains an empty part: the router skips it before looking for an alias"];
    }
    $first = explode('/', $route)[0];
    if (!$stored && qs_project_is_multilingual() && in_array($first, qs_project_language_codes(), true)) {
        return ['status' => 409, 'code' => 'api.error.conflict',
                'message' => "Alias '$alias' starts with the language '$first', which the router takes off before looking for an alias"];
    }
    if (in_array($first, QS_ALIAS_RESERVED, true)) {
        return ['status' => 409, 'code' => 'api.error.conflict', 'message' => "Alias '$alias' uses a reserved path"];
    }
    return null;
}
