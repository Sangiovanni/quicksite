<?php
/**
 * The loader of the example's classes.
 *
 * A class QuickSite\UserExamples\<Name> lives in classes/<Name>.php: the rule
 * is the whole mapping. <Name> is letters and digits, starting with a letter,
 * and is checked before it becomes a path, so a class name that came from
 * outside can name no other file.
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (preg_match('/^QuickSite\\\\UserExamples\\\\([A-Za-z][A-Za-z0-9]*)\z/', $class, $match) !== 1) {
        return;
    }
    $file = __DIR__ . '/classes/' . $match[1] . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
