<?php

/**
 * Runs the shared mutation instrument check with the test files `composer mutate` names.
 *
 * The check's default probe lets Pest scan `tests/`, which Patchwork cannot read under
 * the mutation stream wrapper. The mutation run names its test files, so the probe has
 * to name the same ones to measure that run.
 *
 * Usage: composer test:mutation-instrument
 */

declare(strict_types=1);

chdir(dirname(__DIR__));

$tests = glob('tests/Unit/*Test.php') ?: [];

if ($tests === []) {
    fwrite(STDERR, "check-mutation-instrument: no test file matches tests/Unit/*Test.php\n");
    exit(2);
}

$command = [PHP_BINARY, '.claude/skills/pcov-setup/scripts/check-mutation-instrument.php'];

foreach ($tests as $test) {
    $command[] = '--arg='.$test;
}

$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes);

exit($process === false ? 2 : proc_close($process));
