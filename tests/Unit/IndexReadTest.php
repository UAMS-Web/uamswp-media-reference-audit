<?php

/**
 * UAMS_MRA_Index tells a failed read from one that matched nothing, with `$wpdb` stood in.
 *
 * @see includes/class-index.php
 */

declare(strict_types=1);

/**
 * Install a stand-in for $wpdb whose reads return `$rows` and leave `$error` behind.
 */
function index_read_wpdb(mixed $rows, string $error = ''): void
{
    $GLOBALS['wpdb'] = new class($rows, $error)
    {
        public string $prefix = 'wp_';

        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        public string $last_error = '';

        public function __construct(private readonly mixed $rows, private readonly string $error) {}

        public function prepare(string $query, mixed ...$args): string
        {
            return $query;
        }

        public function get_results(string $query): mixed
        {
            $this->last_error = $this->error;

            return $this->rows;
        }

        public function get_col(string $query): mixed
        {
            $this->last_error = $this->error;

            return $this->rows;
        }
    };
}

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

dataset('index reads', [
    'build_batch' => [static fn (): array => UAMS_MRA_Index::build_batch(7, 10), 'the attachments to build wp_uams_mra_index', [0, 7]],
    'resolve_map' => [static fn (): array => UAMS_MRA_Index::resolve_map(['a.jpg']), 'wp_uams_mra_index', []],
    'filter_attachment_ids' => [static fn (): array => UAMS_MRA_Index::filter_attachment_ids([3]), 'wp_uams_mra_index', []],
]);

it('throws with the index table named when a read fails', function (Closure $read, string $what): void {
    index_read_wpdb([], 'Table is marked as crashed');

    $failure = null;

    try {
        $read();
    } catch (UAMS_MRA_Scan_Read_Exception $uAMSMRAScanReadException) {
        $failure = $uAMSMRAScanReadException;
    }

    expect($failure?->table)->toBe('wp_uams_mra_index')
        ->and($failure?->getMessage())->toBe('Could not read '.$what.': Table is marked as crashed');
})->with('index reads');

it('throws when the query was empty', function (Closure $read, string $what): void {
    index_read_wpdb(null);

    expect($read)->toThrow(UAMS_MRA_Scan_Read_Exception::class, 'Could not read '.$what.': the query was empty');
})->with('index reads');

it('reads no rows as nothing found', function (Closure $read, string $what, array $empty): void {
    index_read_wpdb([]);

    expect($read())->toBe($empty);
})->with('index reads');
