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
function index_read_wpdb(mixed $rows, string $error = '', int|bool $written = 1, string $writeError = ''): void
{
    $GLOBALS['wpdb'] = new class($rows, $error, $written, $writeError)
    {
        public string $prefix = 'wp_';

        public string $posts = 'wp_posts';

        public string $postmeta = 'wp_postmeta';

        public string $last_error = '';

        /** @var list<array{string, list<mixed>}> */
        public array $prepared = [];

        public function __construct(private readonly mixed $rows, private readonly string $error, private readonly int|bool $written, private readonly string $writeError) {}

        public function query(string $query): int|bool
        {
            $this->last_error = $this->writeError;

            return $this->written;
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

it('writes one tuple for each attachment and returns how far it got', function (): void {
    Brain\Monkey\Functions\expect('get_post_meta')->once()->with(8, '_wp_attached_file', true)->andReturn('2025/11/B.jpg');
    index_read_wpdb([(object) ['ID' => '5', 'file' => '2025/11/A.jpg'], (object) ['ID' => '8', 'file' => null]]);

    expect(UAMS_MRA_Index::build_batch(4, 10))->toBe([2, 8])
        ->and(index_read_prepared()[1])->toBe([
            'REPLACE INTO %i (attachment_id, path_norm, base_norm) VALUES (%d,%s,%s),(%d,%s,%s)',
            ['wp_uams_mra_index', 5, '2025/11/a.jpg', 'a.jpg', 8, '2025/11/b.jpg', 'b.jpg'],
        ]);
});

it('throws with the index table named when the write fails', function (string $error, string $reported): void {
    index_read_wpdb([(object) ['ID' => '5', 'file' => 'a.jpg']], '', false, $error);

    $failure = null;

    try {
        UAMS_MRA_Index::build_batch(4, 10);
    } catch (UAMS_MRA_Scan_Write_Exception $uAMSMRAScanWriteException) {
        $failure = $uAMSMRAScanWriteException;
    }

    expect($failure?->table)->toBe('wp_uams_mra_index')
        ->and($failure?->getMessage())->toBe('Could not write wp_uams_mra_index: '.$reported);
})->with([
    'with a database error' => ['Disk full', 'Disk full'],
    'with none' => ['', 'the query was empty'],
]);

it('replaces a byte that is not UTF-8 in a name, on every PHP version', function (): void {
    // Set here, so that a value an earlier call left behind cannot stand in for the restored one.
    mb_substitute_character(0x3F);

    expect(UAMS_MRA_Index::normalize('2025/11/Caf%E9.jpg'))->toBe(['2025/11/caf_.jpg', 'caf_.jpg'])
        // The render check and repoint normalize a base name a second time, so it has to come out the same.
        ->and(UAMS_MRA_Index::normalize('caf_.jpg')[1])->toBe('caf_.jpg')
        ->and(mb_substitute_character())->toBe(0x3F);
});

it('writes nothing when there are no more attachments', function (): void {
    index_read_wpdb([]);

    UAMS_MRA_Index::build_batch(7, 10);

    expect(index_read_prepared())->toHaveCount(1);
});

it('indexes a stored file name that holds a hash whole', function (): void {
    index_read_wpdb([(object) ['ID' => '5', 'file' => '2025/11/report#1.pdf']]);

    UAMS_MRA_Index::build_batch(0, 10);

    $prepared = index_read_prepared();

    expect($prepared[1][1])->toBe(['wp_uams_mra_index', 5, '2025/11/report*1.pdf', 'report*1.pdf']);
});

it('looks a link up both as a URL and as a whole file name', function (): void {
    index_read_wpdb([]);

    UAMS_MRA_Index::resolve_map(['report#1.pdf']);

    expect(index_read_prepared()[0][1])->toBe(['wp_uams_mra_index', 'report', 'report*1.pdf']);
});
