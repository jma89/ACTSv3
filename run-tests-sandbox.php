<?php

declare(strict_types=1);

/**
 * Sandbox test runner.
 *
 * On this sandbox's virtual drive PHP's is_readable() reports false for files
 * that exist and are readable, which makes PHPUnit refuse to load its
 * bootstrap (TextUI/Application.php:339). This wrapper preloads the Composer
 * autoloader directly and then runs PHPUnit with phpunit.sandbox.xml (which
 * has no bootstrap attribute), so the check is never reached.
 *
 * Usage:  Z:\php\php.exe run-tests-sandbox.php [phpunit args...]
 */

require __DIR__ . '/vendor/autoload.php';

use PHPUnit\TextUI\Application;

$argv = array_merge(
    ['phpunit', '--configuration', __DIR__ . '/phpunit.sandbox.xml'],
    array_slice($argv, 1),
);

exit((new Application())->run($argv));
