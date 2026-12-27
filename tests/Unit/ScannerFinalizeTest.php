<?php

/**
 * The reads UAMS_MRA_Scanner makes before it writes a batch of results, with `$wpdb` stood in.
 *
 * The step itself is covered against a real database in tests/Integration/ScannerStepsTest.php.
 *
 * @see includes/class-scanner.php
 */

declare(strict_types=1);

use function Brain\Monkey\Functions\expect as expectCall;
use function Brain\Monkey\Functions\when;

/**
 * Install a stand-in for $wpdb that answers each read in turn and records what was bound and read.
 *
 * @param  list<list<object>>  $answers
 */
function scanner_finalize_wpdb(array $answers): object
{
    return $GLOBALS['wpdb'] = new class($answers)
    {
        public string $prefix = 'wp_';

        public string $posts = 'wp_posts';

        public string $last_error = '';

        /** @var list<array{string, list<mixed>}> */
        public array $reads = [];

        /** @var array{string, list<mixed>} */
        private array $prepared = ['', []];

        /**
         * @param  list<list<object>>  $answers
         */
        public function __construct(private array $answers) {}

        public function prepare(string $query, mixed ...$args): string
        {
            $this->prepared = [(string) preg_replace('/\s+/', ' ', $query), array_values($args)];

            return $query;
        }

        /**
         * @return list<object>
         */
        public function get_results(string $query): array
        {
            $this->reads[] = $this->prepared;

            return array_shift($this->answers) ?? [];
        }
    };
}

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('does not look up parents for a batch with no attached file', function (): void {
    $file = static fn (string $id): object => (object) ['ID' => $id, 'post_parent' => '0', 'post_mime_type' => 'image/jpeg', 'post_date' => '', 'post_title' => ''];
    $wpdb = scanner_finalize_wpdb([[$file('7'), $file('8')], []]);

    when('wp_list_pluck')->alias(static fn (array $rows, string $field): array => array_column($rows, $field));
    expectCall('update_meta_cache')->once()->with('post', [7, 8]);
    // The step asks for the time right after the reads, so this ends it before it writes.
    when('current_time')->alias(static function (): never {
        throw new LogicException('The reads are done.');
    });

    $state = ['step' => 'finalize', 'cursor' => 5, 'settings' => ['batch_finalize' => 10]];

    expect(static fn (): mixed => (new ReflectionMethod(UAMS_MRA_Scanner::class, 'step_finalize'))->invoke(null, $state))
        ->toThrow(LogicException::class, 'The reads are done.')
        ->and($wpdb)->toHaveProperty('reads', [
            ["SELECT ID, post_parent, post_mime_type, post_date, post_title FROM %i WHERE post_type = 'attachment' AND ID > %d ORDER BY ID ASC LIMIT %d", ['wp_posts', 5, 10]],
            ['SELECT attachment_id, COUNT(*) AS total, SUM(CASE WHEN confidence >= 2 THEN 1 ELSE 0 END) AS strong FROM %i WHERE attachment_id IN (%d,%d) GROUP BY attachment_id', ['wp_uams_mra_refs', 7, 8]],
        ]);
});
