<?php

/**
 * Runs `composer mutate`: Pest mutation testing over `includes/`, with the Unit test files named.
 *
 * The test files are named so each mutant child skips the directory scan it cannot do under the
 * mutation stream wrapper. The list is expanded here because Windows does not expand
 * `tests/Unit/*Test.php` in a Composer script.
 *
 * Usage: composer mutate [-- <pest arguments>]
 */

declare(strict_types=1);

chdir(dirname(__DIR__));

$tests = glob('tests/Unit/*Test.php') ?: [];

if ($tests === []) {
    fwrite(STDERR, "mutate: no test file matches tests/Unit/*Test.php\n");
    exit(2);
}

$arguments = array_slice($argv, 1);

$process = proc_open(
    [PHP_BINARY, 'vendor/bin/pest', ...$tests, '--mutate', '--covered-only', '--path=includes', ...$arguments],
    [STDIN, STDOUT, STDERR],
    $pipes
);

exit($process === false ? 2 : proc_close($process));
