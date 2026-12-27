<?php

/**
 * UAMS_MRA_Scanner tries a failed batch three times and then stops the scan, with `$wpdb` stood in.
 *
 * @see includes/class-scanner.php
 */

declare(strict_types=1);

use function Brain\Monkey\Functions\when;

/**
 * Install a stand-in for $wpdb whose reads all return `$rows` and leave `$error` behind, and count them.
 */
function scanner_retry_wpdb(mixed $rows, string $error): object
{
    return $GLOBALS['wpdb'] = new class($rows, $error)
    {
        public string $options = 'wp_options';

        public string $last_error = '';

        public int $reads = 0;

        public function __construct(private readonly mixed $rows, private readonly string $error) {}

        public function prepare(string $query, mixed ...$args): string
        {
            return $query;
        }

        public function get_results(string $query): mixed
        {
            $this->reads++;

            // The scanner retries only its own read exception, so this ends a retry loop that would never stop.
            if ($this->reads > 10) {
                throw new LogicException('The batch was read more than 10 times.');
            }

            $this->last_error = $this->error;

            return $this->rows;
        }
    };
}

beforeEach(function (): void {
    when('__')->returnArg();
});

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('reads a failing batch three times, then stops the scan and names the table', function (mixed $rows, string $error, string $message): void {
    $wpdb = scanner_retry_wpdb($rows, $error);
    $state = ['step' => 'options', 'cursor' => 5, 'settings' => ['batch_meta' => 10]];

    $stopped = (new ReflectionMethod(UAMS_MRA_Scanner::class, 'run_step'))->invoke(null, 'step_options', $state);

    expect($wpdb)->toHaveProperty('reads', 3)
        ->and($stopped)->toBe($state + [
            'error' => ['step' => 'options', 'table' => 'wp_options', 'message' => $message, 'attempts' => 3],
            'message' => 'The scan stopped: the wp_options table could not be read after 3 attempts. '.$message,
        ]);
})->with([
    'a query that failed' => [[], 'gone away', 'Could not read wp_options: gone away'],
    'an empty query' => [null, '', 'Could not read wp_options: the query was empty'],
]);

it('says the table could not be written when a write failed', function (): void {
    $failure = new UAMS_MRA_Scan_Write_Exception('wp_uams_mra_refs', 'disk full');

    $stopped = (new ReflectionMethod(UAMS_MRA_Scanner::class, 'stop'))->invoke(null, ['step' => 'posts'], $failure, 3);

    expect($stopped)->toHaveKey('message', 'The scan stopped: the wp_uams_mra_refs table could not be written after 3 attempts. disk full');
});

it('passes a successful read through', function (): void {
    scanner_retry_wpdb([], '');

    $rows = (new ReflectionMethod(UAMS_MRA_Scanner::class, 'read_rows'))->invoke(null, ['row'], 'wp_options');

    expect($rows)->toBe(['row']);
});
