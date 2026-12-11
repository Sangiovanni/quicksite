<?php
/**
 * The example's entry: the engine runs it when the deployer has no
 * implementation of the user interface of their own, <secure>/user/implementation.php.
 * It registers the loader of the example's classes, loads what its second
 * part answers from, then returns the implementation.
 */

declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

// Roles and memberships answer from the engine's own role and roster
// functions: rosters are kept where the engine keeps them.
require_once dirname(__DIR__) . '/src/functions/AuthManagement.php';
require_once dirname(__DIR__) . '/src/functions/PathManagement.php';

return new QuickSite\UserExamples\Implementation();
