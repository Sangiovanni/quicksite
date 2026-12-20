<?php
/**
 * The example's entry: the engine runs it when the deployer has no
 * implementation of the user interface of their own, <secure>/user/implementation.php.
 * It registers the loader of the example's classes, then returns the
 * implementation.
 */

declare(strict_types=1);

require_once __DIR__ . '/autoload.php';

return new QuickSite\UserExamples\Implementation();
