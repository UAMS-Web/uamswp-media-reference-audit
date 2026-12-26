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
}
