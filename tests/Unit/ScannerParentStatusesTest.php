<?php

/**
 * The parent lookup UAMS_MRA_Scanner makes for a batch of results, with `$wpdb` stood in.
 *
 * The step that calls it is covered against a real database in tests/Integration/ScannerStepsTest.php.
 *
 * @see includes/class-scanner.php
 */

declare(strict_types=1);

use function Brain\Monkey\Functions\when;

/**
 * Install a stand-in for $wpdb that answers every read with `$rows` and records what was bound and read.
 *
 * @param  list<object>  $rows
 */
function scanner_parents_wpdb(array $rows): object
{
    return $GLOBALS['wpdb'] = new class($rows)
    {
        public string $posts = 'wp_posts';

        public string $last_error = '';

        /** @var list<array{string, list<mixed>}> */
        public array $reads = [];

        /** @var array{string, list<mixed>} */
        private array $prepared = ['', []];

        /**
         * @param  list<object>  $rows
         */
        public function __construct(private readonly array $rows) {}

        public function prepare(string $query, mixed ...$args): string
        {
            $this->prepared = [$query, array_values($args)];

            return $query;
        }

        /**
         * @return list<object>
         */
        public function get_results(string $query): array
        {
            $this->reads[] = $this->prepared;

            return $this->rows;
        }
    };
}

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

/**
 * Ask for the parent statuses of files with the given `post_parent` values.
 */
function scanner_parent_statuses(string ...$parents): mixed
{
    when('wp_list_pluck')->alias(static fn (array $rows, string $field): array => array_column($rows, $field));
    $rows = array_map(static fn (string $parent): object => (object) ['post_parent' => $parent], $parents);

    return (new ReflectionMethod(UAMS_MRA_Scanner::class, 'parent_statuses'))->invoke(null, $rows);
}

it('does not look up parents for a batch with no attached file', function (): void {
    $wpdb = scanner_parents_wpdb([]);

    expect(scanner_parent_statuses('0', '0'))->toBe([])
        ->and($wpdb)->toHaveProperty('reads', []);
});

it('reads each parent once and leaves out one that no longer exists', function (): void {
    $wpdb = scanner_parents_wpdb([
        (object) ['ID' => '12', 'post_status' => 'publish'],
        (object) ['ID' => '9', 'post_status' => 'draft'],
    ]);

    expect(scanner_parent_statuses('12', '0', '12', '9', '30'))->toBe([12 => 'publish', 9 => 'draft'])
        ->and($wpdb)->toHaveProperty('reads', [
            ['SELECT ID, post_status FROM %i WHERE ID IN (%d,%d,%d)', ['wp_posts', '12', '9', '30']],
        ]);
});
