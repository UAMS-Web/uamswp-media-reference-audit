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
function index_read_wpdb(mixed $rows, string $error = '', mixed $charset = 'utf8mb4'): void
{
    $GLOBALS['wpdb'] = new class($rows, $error, $charset)
    {
        public string $prefix = 'wp_';

        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        public string $last_error = '';

        /** @var list<array{string, list<mixed>}> */
        public array $prepared = [];

        public function __construct(private readonly mixed $rows, private readonly string $error, private readonly mixed $charset) {}

        public function get_col_charset(string $table, string $column): mixed
        {
            return $this->charset;
        }

        public function prepare(string $query, mixed ...$args): string
        {
            $this->prepared[] = [$query, array_values($args)];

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

/**
 * Every query the stand-in prepared, with the values bound to it.
 *
 * @return list<array{string, list<mixed>}>
 */
function index_read_prepared(): array
{
    /** @var object{prepared: list<array{string, list<mixed>}>} $wpdb */
    $wpdb = $GLOBALS['wpdb'];

    return $wpdb->prepared;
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

it('binds each base name once and maps every row to its ID', function (): void {
    index_read_wpdb([
        (object) ['attachment_id' => '3', 'base_norm' => 'a.jpg'],
        (object) ['attachment_id' => '9', 'base_norm' => 'a.jpg'],
    ]);

    $map = UAMS_MRA_Index::resolve_map(['2025/11/a.jpg', '2025/12/a.jpg', '', '123']);

    expect($map)->toBe(['a.jpg' => [3, 9]])
        ->and(index_read_prepared())->toBe([
            ['SELECT attachment_id, base_norm FROM %i WHERE base_norm IN (%s,%s)', ['wp_uams_mra_index', 'a.jpg', '123']],
        ]);
});

it('binds only real IDs, each once, and returns the ones found as integers', function (): void {
    index_read_wpdb(['3', '5']);

    expect(UAMS_MRA_Index::filter_attachment_ids(['3', 0, 3, 'x', 5]))->toBe([3, 5])
        ->and(index_read_prepared())->toBe([
            ['SELECT attachment_id FROM %i WHERE attachment_id IN (%d,%d)', ['wp_uams_mra_index', 3, 5]],
        ]);
});

it('splits a long list into queries of a fixed size', function (Closure $read, int $size): void {
    index_read_wpdb([]);

    $read($size + 1);

    expect(array_map(static fn (array $call): int => count($call[1]) - 1, index_read_prepared()))->toBe([$size, 1]);
})->with([
    'resolve_map' => [static fn (int $count): array => UAMS_MRA_Index::resolve_map(array_map(static fn (int $i): string => $i.'.jpg', range(1, $count))), 400],
    'filter_attachment_ids' => [static fn (int $count): array => UAMS_MRA_Index::filter_attachment_ids(range(1, $count)), 500],
]);

it('keeps a name that is not UTF-8 only where the index column can hold it', function (mixed $charset, bool $queryable): void {
    index_read_wpdb([], '', $charset);

    expect(UAMS_MRA_Index::is_queryable("caf\xE9.jpg"))->toBe($queryable)
        ->and(UAMS_MRA_Index::is_queryable('café.jpg'))->toBeTrue();
})->with([
    'utf8mb4' => ['utf8mb4', false],
    'utf8' => ['utf8', false],
    'latin1' => ['latin1', true],
    'unknown' => [false, true],
]);
