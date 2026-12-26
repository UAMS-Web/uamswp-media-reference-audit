<?php

/**
 * A failed read in UAMS_MRA_Index stops the scan, the way a failed read in a scan step does.
 *
 * Read as no rows, each of these would leave a referenced file looking unreferenced.
 *
 * @see includes/class-index.php
 */

declare(strict_types=1);

namespace UamswpMediaReferenceAudit\Tests\Integration;

use UAMS_MRA_Index;
use UAMS_MRA_Scanner;
use UAMS_MRA_Store;
use UamswpMediaReferenceAudit\Tests\Support\IntegrationTestCase;
use wpdb;

final class IndexReadFailureTest extends IntegrationTestCase
{
    private bool $suppressedErrors = false;

    public function set_up(): void
    {
        parent::set_up();

        UAMS_MRA_Store::install();
        UAMS_MRA_Store::reset();
        delete_option(UAMS_MRA_Scanner::STATE_OPTION);
    }

    public function tear_down(): void
    {
        if ($this->suppressedErrors) {
            global $wpdb;
            /** @var wpdb $wpdb */
            $wpdb->suppress_errors(false);
        }

        parent::tear_down();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function failedReadProvider(): array
    {
        return [
            'build_batch' => ['build_batch'],
            'resolve_map' => ['resolve_map'],
            'filter_attachment_ids' => ['filter_attachment_ids'],
        ];
    }

    /**
     * @dataProvider failedReadProvider
     */
    public function test_a_failed_index_read_is_tried_three_times_and_then_stops_the_scan(string $method): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $attachment = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg']);
        update_post_meta($attachment, '_wp_attached_file', '2025/11/a.jpg');
        UAMS_MRA_Index::build_batch($attachment - 1, 1);

        /** @var array{baseurl: string} $uploads */
        $uploads = wp_get_upload_dir();
        $index = UAMS_MRA_Store::index_table();

        // The step each method is reached from, the post content that reaches it, and a fragment only its query holds.
        [$step, $content, $fragment] = match ($method) {
            'build_batch' => ['index', '', 'pm.meta_value AS file'],
            'resolve_map' => ['posts', '<img src="'.$uploads['baseurl'].'/2025/11/a.jpg">', 'SELECT attachment_id, base_norm FROM'],
            'filter_attachment_ids' => ['posts', 'wp-image-'.$attachment, "SELECT attachment_id FROM `{$index}`"],
            default => throw new \LogicException('No failed read is set up for '.$method.'.'),
        };

        $cursor = 0;

        if ($content !== '') {
            $cursor = self::factory()->post->create(['post_content' => $content]) - 1;
        }

        $state = [
            'step' => $step,
            'cursor' => $cursor,
            'processed' => 0,
            'attachments' => 1,
            'started' => time(),
            'finished' => 0,
            'site_queue' => [],
            'render_queue' => [],
            'settings' => uams_mra_default_settings(),
            'counts' => [],
            'message' => '',
        ];
        UAMS_MRA_Scanner::set_state($state);

        $wpdb->suppress_errors(true);
        $this->suppressedErrors = true;
        $tries = 0;
        add_filter('query', static function (string $sql) use ($fragment, &$tries): string {
            if (! str_contains($sql, $fragment)) {
                return $sql;
            }

            $tries++;

            return 'SELECT * FROM mra_missing_table';
        });

        $stopped = UAMS_MRA_Scanner::step();

        $this->assertSame(3, $tries);
        $this->assertSame($step, $stopped['step']);
        $this->assertSame($cursor, $stopped['cursor']);
        /** @var array{step: string, table: string, message: string, attempts: int} $error */
        $error = $stopped['error'];
        $this->assertSame($step, $error['step']);
        $this->assertSame($index, $error['table']);
        $this->assertSame(3, $error['attempts']);
        $this->assertStringContainsString($index.': ', $error['message']);
        $this->assertStringContainsString('mra_missing_table', $error['message']);
        $this->assertSame($stopped, UAMS_MRA_Scanner::get_state());
    }

    public function test_a_failed_index_read_in_the_network_step_hands_the_site_back_before_it_stops(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Needs a network.');
        }

        global $wpdb;
        /** @var wpdb $wpdb */
        $this->setExpectedDeprecated('wpmu_new_blog');
        $home = get_current_blog_id();
        $index = UAMS_MRA_Store::index_table();
        $sibling = self::factory()->blog->create();

        /** @var array{baseurl: string} $uploads */
        $uploads = wp_get_upload_dir();

        switch_to_blog($sibling);
        self::factory()->post->create(['post_content' => '<img src="'.$uploads['baseurl'].'/2025/11/a.jpg">']);
        restore_current_blog();

        $state = [
            'step' => 'network',
            'cursor' => 0,
            'processed' => 0,
            'attachments' => 1,
            'started' => time(),
            'finished' => 0,
            'site_queue' => [$sibling],
            'render_queue' => [],
            'settings' => uams_mra_default_settings(),
            'counts' => [],
            'message' => '',
        ];
        UAMS_MRA_Scanner::set_state($state);

        $wpdb->suppress_errors(true);
        $this->suppressedErrors = true;
        add_filter('query', static fn (string $sql): string => str_contains($sql, 'SELECT attachment_id, base_norm FROM') ? 'SELECT * FROM mra_missing_table' : $sql);

        $stopped = UAMS_MRA_Scanner::step();

        $this->assertSame($home, get_current_blog_id());
        $this->assertFalse(ms_is_switched());
        $this->assertSame($index, UAMS_MRA_Store::index_table());
        /** @var array{table: string} $error */
        $error = $stopped['error'];
        $this->assertSame($index, $error['table']);
        $this->assertSame($stopped, UAMS_MRA_Scanner::get_state());
    }

    public function test_a_name_that_is_not_utf_8_does_not_stop_the_scan_or_hide_the_other_names(): void
    {
        $attachment = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg']);
        update_post_meta($attachment, '_wp_attached_file', '2025/11/a.jpg');
        UAMS_MRA_Index::build_batch($attachment - 1, 1);

        /** @var array{baseurl: string} $uploads */
        $uploads = wp_get_upload_dir();
        $folder = $uploads['baseurl'].'/2025/11/';
        // A Latin-1 percent escape, as migrated content carries: it decodes to a byte the index column cannot hold.
        $post = self::factory()->post->create(['post_content' => '<img src="'.$folder.'caf%E9.jpg"><img src="'.$folder.'a.jpg">']);

        UAMS_MRA_Scanner::set_state([
            'step' => 'posts',
            'cursor' => $post - 1,
            'processed' => 0,
            'attachments' => 1,
            'started' => time(),
            'finished' => 0,
            'site_queue' => [],
            'render_queue' => [],
            'settings' => uams_mra_default_settings(),
            'counts' => [],
            'message' => '',
        ]);

        $state = UAMS_MRA_Scanner::step();

        $this->assertArrayNotHasKey('error', $state);
        $this->assertSame([$attachment], UAMS_MRA_Index::resolve_paths(['caf%E9.jpg', 'a.jpg']));
    }

    public function test_a_failed_index_write_is_tried_three_times_and_then_stops_the_scan(): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $attachment = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg']);
        update_post_meta($attachment, '_wp_attached_file', '2025/11/a.jpg');
        $index = UAMS_MRA_Store::index_table();

        UAMS_MRA_Scanner::set_state([
            'step' => 'index',
            'cursor' => $attachment - 1,
            'processed' => 0,
            'attachments' => 1,
            'started' => time(),
            'finished' => 0,
            'site_queue' => [],
            'render_queue' => [],
            'settings' => uams_mra_default_settings(),
            'counts' => [],
            'message' => '',
        ]);

        $tries = 0;
        $fail = static function (string $query) use (&$tries, $index): string {
            if (! str_starts_with($query, 'REPLACE INTO')) {
                return $query;
            }

            $tries++;

            return str_replace($index, 'mra_missing_table', $query);
        };

        $this->suppressedErrors = true;
        $wpdb->suppress_errors(true);
        add_filter('query', $fail);
        $state = UAMS_MRA_Scanner::step();
        remove_filter('query', $fail);

        $this->assertSame(3, $tries);
        $this->assertSame('index', $state['step']);
        $this->assertSame($attachment - 1, $state['cursor']);
        $this->assertArrayHasKey('error', $state);
        /** @var array{table: string, message: string} $error */
        $error = $state['error'];
        $this->assertSame($index, $error['table']);
        $this->assertStringContainsString('mra_missing_table', $error['message']);
        /** @var string $message */
        $message = $state['message'];
        $this->assertStringContainsString('could not be written after 3 attempts', $message);
    }

    public function test_an_attachment_whose_name_decodes_to_bytes_that_are_not_utf_8_is_still_indexed(): void
    {
        $attachment = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg']);
        update_post_meta($attachment, '_wp_attached_file', '2025/11/caf%E9.jpg');

        UAMS_MRA_Index::build_batch($attachment - 1, 1);

        $this->assertSame([$attachment], UAMS_MRA_Index::resolve_paths(['caf%E9.jpg']));
        // As the render check and repoint look it up: by a base name that is already normalized.
        $this->assertSame([$attachment], UAMS_MRA_Index::resolve_paths([UAMS_MRA_Index::normalize('caf%E9.jpg')[1]]));
    }

    public function test_a_failed_index_read_on_a_later_render_page_keeps_the_earlier_pages(): void
    {
        [$first, $firstFiles] = $this->renderParent(['a.jpg']);
        [$second, $secondFiles] = $this->renderParent(['b.jpg']);
        $fetched = $this->servePages([$first => ['a.jpg'], $second => ['b.jpg']]);
        $this->setRenderState([$first, $second]);

        // The first page's lookup succeeds, and every one after it fails.
        $state = $this->stepFailingIndexReads(static fn (int $read): bool => $read > 1);

        $this->assertArrayNotHasKey('error', $state);
        $this->assertSame([$second], $state['render_queue']);
        $this->assertSame(['pages' => 1, 'found' => 1, 'absent' => 0, 'error' => 0, 'offsite' => 0], $state['render_stats']);
        $this->assertSame('found', $this->renderResult($firstFiles[0]));

        $state = UAMS_MRA_Scanner::step();

        $this->assertArrayNotHasKey('error', $state);
        $this->assertSame(['pages' => 2, 'found' => 2, 'absent' => 0, 'error' => 0, 'offsite' => 0], $state['render_stats']);
        $this->assertSame('found', $this->renderResult($secondFiles[0]));
        // The second page is fetched again, and the first is not.
        $this->assertSame([$first, $second, $second], $fetched->getArrayCopy());
    }

    public function test_a_failed_read_of_the_offsite_names_leaves_the_found_files_marked_found(): void
    {
        [$parent, $files] = $this->renderParent(['a.jpg', 'b.jpg']);
        $this->servePages([$parent => ['a.jpg']], 'https://old.example.edu/wp-content/uploads/sites/2/2020/01/b.jpg');
        $this->setRenderState([$parent]);

        // The page's second lookup, of the names it serves from another host, fails once.
        $state = $this->stepFailingIndexReads(static fn (int $read): bool => $read === 2);

        $this->assertArrayNotHasKey('error', $state);
        $this->assertSame(['pages' => 1, 'found' => 1, 'absent' => 0, 'error' => 0, 'offsite' => 1], $state['render_stats']);
        $this->assertSame('found', $this->renderResult($files[0]));
        $this->assertSame('offsite', $this->renderResult($files[1]));
    }

    public function test_a_name_that_decodes_to_a_question_mark_is_found_by_its_base_name(): void
    {
        $id = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg']);
        update_post_meta($id, '_wp_attached_file', '2025/11/plan%3F.jpg');
        UAMS_MRA_Index::build_batch($id - 1, 1);

        [, $base_norm] = UAMS_MRA_Index::normalize('2025/11/plan%3F.jpg');

        // The rendered-page check and repoint both look up a name that is already normalized.
        $this->assertSame([$id], UAMS_MRA_Index::resolve_paths([$base_norm]));
        $this->assertSame([$base_norm => [$id]], UAMS_MRA_Index::resolve_map([$base_norm]));
    }

    public function test_a_stored_name_with_a_hash_is_found_from_an_escaped_and_from_a_literal_link(): void
    {
        $id = self::factory()->attachment->create(['post_mime_type' => 'application/pdf']);
        update_post_meta($id, '_wp_attached_file', '2025/11/report#1.pdf');
        UAMS_MRA_Index::build_batch($id - 1, 1);

        $this->assertSame([$id], UAMS_MRA_Index::resolve_paths(['2025/11/report%231.pdf']));
        $this->assertSame([$id], UAMS_MRA_Index::resolve_paths(['2025/11/report#1.pdf']));
    }

    public function test_a_link_with_a_query_string_still_finds_its_file(): void
    {
        $id = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg']);
        update_post_meta($id, '_wp_attached_file', '2025/11/hero.jpg');
        UAMS_MRA_Index::build_batch($id - 1, 1);

        $this->assertSame([$id], UAMS_MRA_Index::resolve_paths(['2025/11/hero-300x200.jpg?ver=3#top']));
    }

    /**
     * @return array<string, array{string, string}> The stored name and the name in the other host's link.
     */
    public static function foreignLinks(): array
    {
        return [
            'an unescaped hash' => ['report#1.pdf', 'report#1.pdf'],
            'an escaped hash' => ['report#1.pdf', 'report%231.pdf'],
            'a query string' => ['report.pdf', 'report.pdf?from=a.png'],
        ];
    }

    /**
     * @dataProvider foreignLinks
     */
    public function test_a_file_served_by_another_host_is_matched_by_its_name(string $stored, string $linked): void
    {
        [$parent, $files] = $this->renderParent([$stored]);
        $this->servePages([$parent => []], 'https://old.example.edu/wp-content/uploads/sites/2/2020/01/'.$linked);
        $this->setRenderState([$parent]);

        UAMS_MRA_Scanner::step();

        $this->assertSame('offsite', $this->renderResult($files[0]));
    }

    /**
     * @return array<string, array{string, string, string, list<string>}> The store method, part of its write, the table it writes, and the files the page shows.
     */
    public static function storeWrites(): array
    {
        return [
            'a reference' => ['add_refs', 'INSERT IGNORE INTO', 'refs_table', ['a.jpg']],
            'a count' => ['recount_refs', 'r.ref_count = COALESCE', 'results_table', ['a.jpg']],
            'the result of a file the page shows' => ['set_render_state', 'SET render_state', 'results_table', ['a.jpg']],
            'the result of a file the page does not show' => ['set_render_state', 'SET render_state', 'results_table', []],
        ];
    }

    /**
     * @dataProvider storeWrites
     *
     * @param  list<string>  $shown
     */
    public function test_a_failed_reference_or_result_write_is_tried_three_times_and_then_stops_the_scan(string $method, string $part, string $table, array $shown): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        [$parent] = $this->renderParent(['a.jpg']);
        $this->servePages([$parent => $shown]);
        $this->setRenderState([$parent]);

        /** @var string $name */
        $name = UAMS_MRA_Store::{$table}();
        $failed = 0;
        $filter = static function (string $query) use (&$failed, $part, $name): string {
            if (! str_contains($query, $part) || ! str_contains($query, $name)) {
                return $query;
            }

            $failed++;

            return str_replace($name, 'mra_missing_table', $query);
        };

        $this->suppressedErrors = true;
        $wpdb->suppress_errors(true);
        add_filter('query', $filter);
        $state = UAMS_MRA_Scanner::step();
        remove_filter('query', $filter);

        $this->assertSame(3, $failed, $method);
        $this->assertArrayHasKey('error', $state);
        $this->assertIsArray($state['error']);
        $this->assertIsString($state['message']);
        $this->assertSame($name, $state['error']['table']);
        $this->assertStringContainsString($name.' table could not be written', $state['message']);
        $this->assertSame('render', $state['step']);
        $this->assertSame([$parent], $state['render_queue']);
    }

    public function test_a_failed_write_on_a_later_render_page_is_retried_and_counts_the_page_once(): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        [$first] = $this->renderParent(['a.jpg']);
        [$second, $secondFiles] = $this->renderParent(['b.jpg']);
        $this->servePages([$first => ['a.jpg'], $second => ['b.jpg']]);
        $this->setRenderState([$first, $second]);
        $results = UAMS_MRA_Store::results_table();
        $writes = 0;
        // The second page's render result fails to save, once.
        $filter = static function (string $query) use (&$writes, $results): string {
            if (! str_contains($query, 'SET render_state') || ++$writes !== 2) {
                return $query;
            }

            return str_replace($results, 'mra_missing_table', $query);
        };

        $this->suppressedErrors = true;
        $wpdb->suppress_errors(true);
        add_filter('query', $filter);
        $state = UAMS_MRA_Scanner::step();
        remove_filter('query', $filter);

        $this->assertArrayNotHasKey('error', $state);
        $this->assertSame([$second], $state['render_queue']);
        $this->assertSame(['pages' => 1, 'found' => 1, 'absent' => 0, 'error' => 0, 'offsite' => 0], $state['render_stats']);

        $state = UAMS_MRA_Scanner::step();

        $this->assertSame(['pages' => 2, 'found' => 2, 'absent' => 0, 'error' => 0, 'offsite' => 0], $state['render_stats']);
        $this->assertSame('found', $this->renderResult($secondFiles[0]));
    }

    public function test_a_file_whose_count_failed_is_counted_even_when_the_retried_page_no_longer_shows_it(): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        [$parent] = $this->renderParent(['a.jpg']);
        [, $others] = $this->renderParent(['b.jpg']);
        $results = UAMS_MRA_Store::results_table();
        $fetches = 0;
        $counts = 0;

        // The first fetch shows the other parent's file, and the retry's fetch does not.
        add_filter('pre_http_request', static function () use (&$fetches): array {
            /** @var array{baseurl: string} $uploads */
            $uploads = wp_get_upload_dir();
            $body = ++$fetches === 1 ? '<img src="'.$uploads['baseurl'].'/2025/11/b.jpg">' : '<p>page</p>';

            return ['headers' => [], 'body' => $body, 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
        });
        $this->setRenderState([$parent]);
        $filter = static function (string $query) use (&$counts, $results): string {
            if (! str_contains($query, 'r.ref_count = COALESCE') || ++$counts !== 1) {
                return $query;
            }

            return str_replace($results, 'mra_missing_table', $query);
        };

        $this->suppressedErrors = true;
        $wpdb->suppress_errors(true);
        add_filter('query', $filter);
        $state = UAMS_MRA_Scanner::step();
        remove_filter('query', $filter);

        $this->assertArrayNotHasKey('error', $state);
        $this->assertSame('1', $wpdb->get_var($wpdb->prepare('SELECT ref_count FROM %i WHERE attachment_id = %d', $results, $others[0])));
    }

    public function test_a_failed_closing_recount_is_taken_again_without_fetching_the_pages_again(): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        [$parent] = $this->renderParent(['a.jpg']);
        $fetched = $this->servePages([$parent => ['a.jpg']]);
        $this->setRenderState([$parent]);
        $results = UAMS_MRA_Store::results_table();
        $filter = static fn (string $query): string => str_contains($query, "source_type = 'render' )")
            ? str_replace($results, 'mra_missing_table', $query)
            : $query;

        $this->suppressedErrors = true;
        $wpdb->suppress_errors(true);
        add_filter('query', $filter);
        $state = UAMS_MRA_Scanner::step();

        $this->assertArrayNotHasKey('error', $state);
        $this->assertSame('render', $state['step']);
        $this->assertSame([], $state['render_queue']);
        $this->assertSame(['pages' => 1, 'found' => 1, 'absent' => 0, 'error' => 0, 'offsite' => 0], $state['render_stats']);

        // It goes on failing, so the scan stops.
        $state = UAMS_MRA_Scanner::step();
        remove_filter('query', $filter);

        $this->assertIsArray($state['error']);
        $this->assertSame($results, $state['error']['table']);
        $this->assertSame([$parent], $fetched->getArrayCopy());
    }

    /**
     * A published page with unexplained files attached to it.
     *
     * @param  list<string>  $names
     * @return array{int, list<int>} The page ID and the attachment IDs.
     */
    private function renderParent(array $names): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $parent = self::factory()->post->create(['post_status' => 'publish']);
        $ids = [];

        foreach ($names as $name) {
            $id = self::factory()->attachment->create(['post_mime_type' => 'image/jpeg', 'post_parent' => $parent]);
            update_post_meta($id, '_wp_attached_file', '2025/11/'.$name);
            UAMS_MRA_Index::build_batch($id - 1, 1);
            $wpdb->replace(UAMS_MRA_Store::results_table(), ['attachment_id' => $id, 'parent_id' => $parent, 'is_attached' => 1, 'ref_count' => 0]);
            $ids[] = $id;
        }

        return [$parent, $ids];
    }

    /**
     * Answer the render check's requests, one page of uploads images per parent.
     *
     * @param  array<int, list<string>>  $pages  Parent ID => names of the local files its page shows.
     * @param  string  $foreign  An image each page serves from another host, or none.
     * @return \ArrayObject<int, int> The parent IDs, in the order their pages were fetched.
     */
    private function servePages(array $pages, string $foreign = ''): \ArrayObject
    {
        /** @var array{baseurl: string} $uploads */
        $uploads = wp_get_upload_dir();
        /** @var \ArrayObject<int, int> $fetched */
        $fetched = new \ArrayObject;
        $links = [];

        foreach (array_keys($pages) as $parent) {
            $links[(string) get_permalink($parent)] = $parent;
        }

        add_filter('pre_http_request', static function ($pre, array $args, string $url) use ($pages, $foreign, $uploads, $links, $fetched) {
            foreach ($links as $link => $parent) {
                if (str_starts_with($url, $link)) {
                    $fetched->append($parent);
                    $body = $foreign === '' ? '' : '<img src="'.$foreign.'">';

                    foreach ($pages[$parent] as $name) {
                        $body .= '<img src="'.$uploads['baseurl'].'/2025/11/'.$name.'">';
                    }

                    return ['headers' => [], 'body' => $body, 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
                }
            }

            return $pre;
        }, 10, 3);

        return $fetched;
    }

    /**
     * @param  list<int>  $queue
     */
    private function setRenderState(array $queue): void
    {
        UAMS_MRA_Scanner::set_state([
            'step' => 'render',
            'cursor' => 0,
            'processed' => 0,
            'attachments' => 2,
            'started' => time(),
            'finished' => 0,
            'site_queue' => [],
            'render_queue' => $queue,
            'settings' => uams_mra_default_settings(),
            'counts' => [],
            'message' => '',
        ]);
    }

    /**
     * Take one scan step while the chosen reads of the index by name fail.
     *
     * @param  \Closure(int): bool  $fails  Whether the read with this number, from 1, fails.
     * @return array<string, mixed>
     */
    private function stepFailingIndexReads(\Closure $fails): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $index = UAMS_MRA_Store::index_table();
        $read = 0;
        $filter = static function (string $query) use (&$read, $fails, $index): string {
            if (! str_contains($query, 'SELECT attachment_id, base_norm FROM') || ! $fails(++$read)) {
                return $query;
            }

            return str_replace($index, 'mra_missing_table', $query);
        };

        $this->suppressedErrors = true;
        $wpdb->suppress_errors(true);
        add_filter('query', $filter);
        $state = UAMS_MRA_Scanner::step();
        remove_filter('query', $filter);

        return $state;
    }

    private function renderResult(int $attachment): string
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $table = UAMS_MRA_Store::results_table();

        return (string) $wpdb->get_var($wpdb->prepare('SELECT render_state FROM %i WHERE attachment_id = %d', $table, $attachment));
    }
}
