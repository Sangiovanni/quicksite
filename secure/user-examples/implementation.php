<?php
/**
 * The example's entry: the engine runs it when the deployer has no
 * implementation of the user interface of their own, <secure>/user/implementation.php.
 * It loads what the example's parts answer from, registers the loader of the
 * example's classes, then returns their implementation.
 */

declare(strict_types=1);

// The parts answer from the engine's own account, session and roster
// functions: accounts, sessions and rosters are kept where the engine keeps
// them.
require_once dirname(__DIR__) . '/src/functions/AuthManagement.php';
require_once dirname(__DIR__) . '/src/functions/PathManagement.php';

// A class QuickSite\UserExamples\<Name> lives in classes/<Name>.php: the rule
// is the whole mapping. <Name> is letters and digits, starting with a letter,
// and is checked before it becomes a path, so a class name that came from
// outside can name no other file.
spl_autoload_register(static function (string $class): void {
    if (preg_match('/^QuickSite\\\\UserExamples\\\\([A-Za-z][A-Za-z0-9]*)\z/', $class, $match) !== 1) {
        return;
    }
    $file = __DIR__ . '/classes/' . $match[1] . '.php';
    if (is_file($file)) {
        require $file;
    }
});

return new QuickSite\UserExamples\Implementation();
