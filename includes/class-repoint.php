<?php

/**
 * Repoint offsite URLs at the copy this library already holds.
 *
 * The narrow half of a media migration, and the half that needs no network
 * transfer: where a page serves Foo.pdf from the host this site moved off and
 * this library already contains Foo.pdf, the stored URL is rewritten to the
 * local attachment. Nothing is downloaded, no attachment is created, and no
 * duplicate appears.
 *
 * Two phases, both batched, and the first one only reads:
 *
 *   plan  -- for every offsite URL, find the local candidate and compare the
 *            two files by size over HTTP. Writes a verdict, changes nothing.
 *   apply -- rewrite the rows the plan cleared, one row at a time, re-reading
 *            each value first so a page edited since the scan is left alone.
 *
 * Only "identical" is eligible by default. "resized" is offered as an opt-in
 * because the evidence is weaker: the library has an image of that name and
 * WordPress has a size to match, but the bytes are not the same. Everything
 * else is reported and never touched.
 */
defined('ABSPATH') || exit;

/**
 * Plans and applies URL repointing.
 *
 * @phpstan-type RepointGroup array{url: string, hashes: list<string>, fallback?: string}
 * @phpstan-type RepointJob array{phase: string, total: int, done: int, applied: int, failed: int, skipped: int, message: string, updated?: int, resized?: int, queue?: list<RepointGroup>}
 * @phpstan-type RepointApplyJob array{phase: string, total: int, done: int, applied: int, failed: int, skipped: int, message: string, updated?: int, resized: int}
 * @phpstan-type RepointSideloadJob array{phase: string, total: int, done: int, applied: int, failed: int, skipped: int, message: string, updated?: int, queue: list<RepointGroup>}
 */
class UAMS_MRA_Repoint
{
    /**
     * Option holding the current job.
     */
    const STATE_OPTION = 'uams_mra_repoint_state';

    /**
     * Option holding the last fatal error a job died on.
     */
    const FATAL_OPTION = 'uams_mra_repoint_fatal';

    /* ---------------------------------------------------------------------
     * Fatal capture
     * ------------------------------------------------------------------ */

    /**
     * Record whatever kills the request, so it can be read without a log file.
     *
     * A fatal -- memory exhausted, a hook in another plugin blowing up, a call
     * to something that is not there -- ends the request without a response, so
     * the browser learns only that nothing came back. On a host with no shell
     * and no reachable error log, that is the end of the trail.
     *
     * A shutdown handler still runs after a fatal, and error_get_last() still
     * has it, so the message is parked in an option for the screen to show.
     *
     * @param  string  $context  What was being attempted.
     */
    public static function watch_for_fatal($context = ''): void
    {
        delete_option(self::FATAL_OPTION);

        register_shutdown_function(
            static function () use ($context): void {
                $record = self::fatal_record(error_get_last(), $context);

                if ($record !== null) {
                    update_option(self::FATAL_OPTION, $record, false);
                }
            }
        );
    }

    /**
     * The record to keep for the last error, or null when it was not a fatal.
     *
     * @param  array|null  $error  What `error_get_last()` returned.
     * @param  string  $context  What was being attempted.
     * @param  array{type: int, message: string, file: string, line: int|string}|array{}|null  $error
     * @return array{message: string, file: string, line: int, context: string, when: int}|null Message, file, line, context and time.
     */
    public static function fatal_record($error, $context): ?array
    {
        if (! $error || ! in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return null;
        }

        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return [
            'message' => $error['message'],
            'file' => $error['file'],
            'line' => (int) $error['line'],
            'context' => $context,
            'when' => time(),
        ];
    }

    /**
     * The last captured fatal, if there is one.
     *
     * @return array<string, mixed>
     */
    public static function last_fatal(): array
    {
        $fatal = get_option(self::FATAL_OPTION, []);

        /** @var array<string, mixed> $typed */
        $typed = is_array($fatal) ? $fatal : [];

        return $typed;
    }

    /**
     * Forget the recorded fatal.
     */
    public static function clear_fatal(): void
    {
        delete_option(self::FATAL_OPTION);
    }

    /**
     * What the current batch is about to attempt, for the fatal record.
     */
    public static function next_target(): string
    {
        /** @var array{phase?: string, queue?: list<array{url?: string}>} $job */
        $job = self::get_job();

        if (empty($job['queue'][0]['url'])) {
            // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveStringCast
            return (string) ($job['phase'] ?? '');
        }

        return ($job['phase'] ?? '').': '.$job['queue'][0]['url'];
    }

    /**
     * Verdicts a person can act on, weakest last.
     *
     * @param  bool  $include_resized  Also treat a same-name-different-bytes image as eligible.
     * @return list<string>
     */
    public static function eligible_verdicts($include_resized = false): array
    {
        // A side-loaded file was fetched from the very URL being replaced, so it
        // is at least as safe as an identical match and never needs opting in.
        $base = ['identical', 'sideloaded'];

        return $include_resized ? array_merge($base, ['resized']) : $base;
    }

    /**
     * Every verdict the plan can reach, with what it means.
     *
     * @return array<string, mixed>
     */
    public static function verdicts(): array
    {
        return [
            'identical' => __('The local file has the same name and the same size. The contents were not compared.', 'uams-mra'),
            'resized' => __('The library holds this image, but not at the same byte size. Look before including these.', 'uams-mra'),
            'differs' => __('Same filename, different file. Someone has to decide which one is wanted.', 'uams-mra'),
            'ambiguous' => __('More than one local attachment shares this filename, so there is no single right target.', 'uams-mra'),
            'missing' => __('The library lists this file, but it is not on the server. Nothing is changed.', 'uams-mra'),
            'nolocal' => __('Nothing in this library has this filename. Pull it over below.', 'uams-mra'),
            'unreachable' => __('The other host did not return the file, so the two could not be compared.', 'uams-mra'),
            'sideloaded' => __('Pulled into this library from the other host. Ready to repoint.', 'uams-mra'),
            'fetchfailed' => __('The download failed. Nothing was added.', 'uams-mra'),
            'toobig' => __('Larger than the size limit in Scan settings. Nothing was added.', 'uams-mra'),
            'rejected' => __('WordPress refused the file type on upload. Nothing was added.', 'uams-mra'),
            'crashed' => __('Handling this file killed the request outright. It has been set aside so the rest can run; it needs doing by hand.', 'uams-mra'),
        ];
    }

    /* ---------------------------------------------------------------------
     * Job state
     * ------------------------------------------------------------------ */
    /**
     * Current job.
     *
     * @return array<string, mixed>
     */
    public static function get_job(): array
    {
        $job = get_option(self::STATE_OPTION, []);

        /** @var array<string, mixed> $typed */
        $typed = is_array($job) ? $job : [];

        return $typed;
    }

    /**
     * Persist the job.
     *
     * @param  array  $job  Job.
     * @param  RepointJob  $job
     */
    protected static function put_job(array $job): void
    {
        // Stamped on every batch so a job that stopped being driven can be told
        // apart from one still working.
        $job['updated'] = time();

        update_option(self::STATE_OPTION, $job, false);
    }

    /**
     * How long a job may sit untouched before it stops counting as running.
     *
     * A batch is one file at most, and the browser fires the next request the
     * moment one returns, so a real job never goes quiet for long. A gap past
     * this means the tab was closed or the request died -- and treating that as
     * "still running" forever would lock the scan out with nothing to click.
     *
     * @return int Seconds.
     */
    protected static function stall_timeout(): int
    {
        /** @var int|float|string $timeout */
        $timeout = apply_filters('uams_mra_repoint_stall_timeout', 5 * MINUTE_IN_SECONDS);

        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return (int) $timeout;
    }

    /**
     * Throw the job away.
     */
    public static function discard(): void
    {
        delete_option(self::STATE_OPTION);
    }

    /**
     * Begin the read-only planning pass.
     *
     * @return RepointJob Job.
     */
    public static function start_plan(): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $t = UAMS_MRA_Store::offsite_table();

        // A previous plan is cleared rather than resumed. Content moves, and a
        // verdict from before the last scan is not evidence about now. A file
        // pulled over is the exception while its attachment exists: the index
        // does not learn of it until the next scan, so comparing it again would
        // call it missing and offer to pull a second copy.
        /** @var string $statement */
        $statement = $wpdb->prepare("UPDATE %i o LEFT JOIN %i p ON p.ID = o.local_id AND p.post_type = 'attachment' SET o.verdict = '', o.local_id = 0, o.remote_bytes = 0, o.local_bytes = 0, o.target_url = '', o.checked_at = '0000-00-00 00:00:00' WHERE o.applied = 0 AND (o.verdict <> 'sideloaded' OR p.ID IS NULL)", $t, $wpdb->posts);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the statement was built by `prepare()` above.
        $wpdb->query($statement);

        // A kept row still has to have its file: one removed from the server since the pull is not one to repoint to.
        /** @var list<object{local_id: string, target_url: string}> $pulled */
        $pulled = $wpdb->get_results($wpdb->prepare("SELECT DISTINCT local_id, target_url FROM %i WHERE verdict = 'sideloaded' AND applied = 0", $t));

        foreach ($pulled as $row) {
            $file = get_attached_file((int) $row->local_id);
            $path = (string) wp_parse_url($row->target_url, PHP_URL_PATH);

            if ($file && is_file(dirname($file).'/'.wp_basename($path))) {
                continue;
            }

            /** @var string $statement */
            $statement = $wpdb->prepare("UPDATE %i SET verdict = 'missing', target_url = '' WHERE verdict = 'sideloaded' AND applied = 0 AND target_url = %s", $t, $row->target_url);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the statement was built by `prepare()` above.
            $wpdb->query($statement);
        }

        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(DISTINCT url_hash) FROM %i WHERE verdict = '' AND applied = 0", $t));

        $job = [
            'phase' => 'plan',
            'total' => $total,
            'done' => 0,
            'applied' => 0,
            'failed' => 0,
            'skipped' => 0,
            'message' => __('Comparing each file with the copy in this library', 'uams-mra'),
        ];

        self::put_job($job);

        return $job;
    }

    /**
     * Begin the writing pass.
     *
     * @param  bool  $include_resized  Also repoint the weaker "resized" matches.
     * @return RepointApplyJob Job.
     */
    public static function start_apply($include_resized = false): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        if (UAMS_MRA_Store::offsite_needs_rescan()) {
            // A stale job is already done, so no caller reads its `resized` entry.
            /** @var RepointApplyJob $stale */
            $stale = self::stale_job();

            return $stale;
        }

        $t = UAMS_MRA_Store::offsite_table();
        $verdicts = self::eligible_verdicts($include_resized);
        // The list holds fixed verdict names with nothing to escape, so escaping them changes nothing.
        // @pest-mutate-ignore:UnwrapArrayMap
        /** @var literal-string $verdict_list */
        $verdict_list = implode("','", array_map(esc_sql(...), $verdicts));
        $in = "'".$verdict_list."'";

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list holds integers cast with `intval()` or a fixed set of verdict names escaped with `esc_sql()`.
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE applied = 0 AND target_url <> '' AND verdict IN ({$in})", $t));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $job = [
            'phase' => 'apply',
            'resized' => $include_resized ? 1 : 0,
            'total' => $total,
            'done' => 0,
            'applied' => 0,
            'failed' => 0,
            'skipped' => 0,
            'message' => __('Rewriting stored URLs', 'uams-mra'),
        ];

        self::put_job($job);

        return $job;
    }

    /**
     * Is a repoint or side-load job part-way through.
     */
    public static function is_running(): bool
    {
        /** @var array{phase?: string, updated?: int|string} $job */
        $job = self::get_job();

        if ($job === [] || 'done' === ($job['phase'] ?? 'done')) {
            return false;
        }

        // A stored timestamp is numeric either way, and the check below treats a non-numeric one as zero.
        // @pest-mutate-ignore:RemoveIntegerCast
        $updated = (int) ($job['updated'] ?? 0);

        // No timestamp means it was written by an older version. Treat it as
        // stale rather than blocking on it indefinitely.
        if (! $updated) {
            return false;
        }

        return (time() - $updated) < self::stall_timeout();
    }

    /**
     * A finished job that did nothing, because the report is out of date.
     *
     * @return RepointJob Job.
     */
    protected static function stale_job(): array
    {
        $job = [
            'phase' => 'done',
            'total' => 0,
            'done' => 0,
            'applied' => 0,
            'failed' => 0,
            'skipped' => 0,
            'message' => __('This report was built by an older version and does not record which database row each URL sits in. Run a scan first.', 'uams-mra'),
        ];

        self::put_job($job);

        return $job;
    }

    /**
     * Run one batch.
     *
     * @return array<string, mixed> Job.
     */
    public static function step()
    {
        $job = self::get_job();

        if ($job === [] || 'done' === ($job['phase'] ?? 'done')) {
            return $job;
        }

        // A stored job that is not empty and not done is a job.
        /** @var RepointJob $job */
        if ($job['phase'] === 'plan') {
            $job = self::step_plan($job);
        } elseif ($job['phase'] === 'sideload') {
            $job = self::step_sideload($job);
        } else {
            $job = self::step_apply($job);
        }

        self::put_job($job);

        return $job;
    }

    /**
     * Batch size for whichever phase is running.
     */
    protected static function batch(): int
    {
        $settings = uams_mra_settings();
        $defaults = uams_mra_default_settings();

        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return max(1, min(25, (int) ($settings['batch_repoint'] ?? $defaults['batch_repoint'])));
    }

    /* ---------------------------------------------------------------------
     * Plan
     * ------------------------------------------------------------------ */

    /**
     * Compare a batch of offsite URLs with the local library.
     *
     * @param  array  $job  Job.
     * @param  RepointJob  $job
     * @return RepointJob
     */
    protected static function step_plan($job)
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $t = UAMS_MRA_Store::offsite_table();

        /** @var list<object{url_hash: string, url: string, base_norm: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT url_hash, url, base_norm FROM %i
				 WHERE verdict = '' AND applied = 0
				 GROUP BY url_hash, url, base_norm
				 ORDER BY url_hash ASC LIMIT %d",
                $t,
                self::batch()
            )
        );

        // With no rows the loop below does nothing and the same job is returned, so the early return changes nothing.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (empty($rows)) {
            $job['phase'] = 'done';
            $job['message'] = __('Comparison finished', 'uams-mra');

            return $job;
        }

        foreach ($rows as $row) {
            $verdict = self::classify($row->url, $row->base_norm);

            /** @var string $statement */
            $statement = $wpdb->prepare(
                'UPDATE %i SET verdict = %s, local_id = %d, remote_bytes = %d, local_bytes = %d, target_url = %s, checked_at = %s
					 WHERE url_hash = %s AND applied = 0',
                $t,
                $verdict['verdict'],
                $verdict['local_id'],
                $verdict['remote_bytes'],
                $verdict['local_bytes'],
                $verdict['target_url'],
                current_time('mysql'),
                $row->url_hash
            );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the statement was built by `prepare()` above.
            $wpdb->query($statement);

            $job['done']++;
        }

        return $job;
    }

    /**
     * Decide what one offsite URL is, relative to this library.
     *
     * @param  string  $url  Offsite URL.
     * @param  string  $base_norm  Normalized filename.
     * @return array{verdict: string, local_id: int, remote_bytes: int, local_bytes: int, target_url: string} {verdict, local_id, remote_bytes, local_bytes, target_url}
     */
    protected static function classify($url, $base_norm): array
    {
        $out = [
            'verdict' => 'nolocal',
            'local_id' => 0,
            'remote_bytes' => 0,
            'local_bytes' => 0,
            'target_url' => '',
        ];

        // The index is as old as the last scan. An attachment deleted since has no URL, and is not a candidate.
        $candidates = [];

        foreach (UAMS_MRA_Index::resolve_paths([$base_norm]) as $id) {
            $found = wp_get_attachment_url($id);

            if ($found) {
                $candidates[$id] = $found;
            }
        }

        if ($candidates === []) {
            return $out;
        }

        if (count($candidates) > 1) {
            $out['verdict'] = 'ambiguous';

            return $out;
        }

        $local_id = key($candidates);
        $local_url = $candidates[$local_id];
        $out['local_id'] = $local_id;
        $sized = self::parse_size($url);
        $match = $sized ? self::local_size_file($local_id, $sized[0], $sized[1]) : null;
        $file = get_attached_file($local_id);

        // A size that matched was read from the server. Without one the target is the original, which has to be there.
        if (! $match && (! $file || ! is_file($file))) {
            $out['verdict'] = 'missing';

            return $out;
        }

        $remote = self::remote_size($url);

        if ($remote === null) {
            $out['verdict'] = 'unreachable';

            return $out;
        }

        $out['remote_bytes'] = $remote;

        if ($sized) {
            if ($match) {
                $out['local_bytes'] = $match['bytes'];
                $out['target_url'] = $match['url'];
                $out['verdict'] = ($match['bytes'] === $remote) ? 'identical' : 'resized';

                return $out;
            }

            // The library has the image but not that size. The full size is the
            // only honest target, and it is a different file from what the page
            // serves today, so this never counts as identical.
            $out['local_bytes'] = self::local_original_size($local_id);
            $out['target_url'] = $local_url;
            $out['verdict'] = 'resized';

            return $out;
        }

        $out['local_bytes'] = self::local_original_size($local_id);
        $out['target_url'] = $local_url;
        $out['verdict'] = ($out['local_bytes'] === $remote) ? 'identical' : 'differs';

        return $out;
    }

    /**
     * Size of a remote file, or null if it could not be read.
     *
     * @param  string  $url  URL.
     */
    protected static function remote_size($url): ?int
    {
        /** @var string $version */
        $version = UAMS_MRA_VERSION;
        /** @var array{timeout: int, redirection: int, sslverify: bool, user-agent: string} $args */
        $args = apply_filters(
            'uams_mra_repoint_request_args',
            [
                'timeout' => 15,
                'redirection' => 3,
                'sslverify' => apply_filters('uams_mra_render_sslverify', true),
                'user-agent' => 'UAMS-Media-Reference-Audit/'.$version.' (+'.home_url().')',
            ],
            $url
        );

        $response = wp_safe_remote_head($url, $args);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $length = wp_remote_retrieve_header($response, 'content-length');

        // A header sent twice comes back as a list; the first value is the one a client reads.
        if (is_array($length)) {
            $length = reset($length);
        }

        /** @var string|false $length */

        // The return type is ?int, which converts a numeric string to the same integer, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return ($length === '' || $length === false) ? null : (int) $length;
    }

    /**
     * Width and height a URL asks for, or null when it names the original.
     *
     * @param  string  $url  URL.
     * @return array{int, int}|null {width, height}
     */
    protected static function parse_size($url): ?array
    {
        // A URL with no path makes wp_parse_url() return null or false, which basename() reads as an empty string, so the cast changes nothing but a deprecation notice.
        // @pest-mutate-ignore:RemoveStringCast
        $base = basename((string) wp_parse_url($url, PHP_URL_PATH));

        if (preg_match('#-(\d{1,5})x(\d{1,5})(?:-[a-z]{1,4})?\.[a-zA-Z0-9]{2,5}$#i', $base, $m)) {
            return [(int) $m[1], (int) $m[2]];
        }

        return null;
    }

    /**
     * The generated size of a local attachment matching these dimensions.
     *
     * @param  int  $attachment_id  Attachment.
     * @param  int  $width  Width.
     * @param  int  $height  Height.
     * @return array{bytes: int, url: string}|null {bytes, url}
     */
    protected static function local_size_file($attachment_id, $width, $height): ?array
    {
        $meta = wp_get_attachment_metadata($attachment_id);

        if (! is_array($meta) || empty($meta['sizes'])) {
            return null;
        }

        $file = get_attached_file($attachment_id);
        // dirname() converts a false path to an empty string itself, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $dir = trailingslashit(dirname((string) $file));
        // dirname() converts a false URL to an empty string itself, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $base = (string) wp_get_attachment_url($attachment_id);
        $base = trailingslashit(dirname($base));

        /** @var array<array{file?: string, width?: int, height?: int}> $sizes */
        $sizes = $meta['sizes'];

        foreach ($sizes as $size) {
            if (empty($size['file'])) {
                continue;
            }

            if ((int) ($size['width'] ?? 0) !== $width || (int) ($size['height'] ?? 0) !== $height) {
                continue;
            }

            $path = $dir.$size['file'];

            if (! is_readable($path) || ! is_file($path)) {
                continue;
            }

            return [
                // filesize() returns an integer for a file that passed is_file(), so the cast changes nothing.
                // @pest-mutate-ignore:RemoveIntegerCast
                'bytes' => (int) filesize($path),
                'url' => $base.$size['file'],
            ];
        }

        return null;
    }

    /**
     * Size on disk of the attachment's own file.
     *
     * @param  int  $attachment_id  Attachment.
     */
    protected static function local_original_size($attachment_id): int
    {
        $path = get_attached_file($attachment_id);

        $readable = $path && is_readable($path);

        // filesize() returns an integer for a file that passed is_file(), and the return type is int, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return ($readable && is_file($path)) ? (int) filesize($path) : 0;
    }

    /**
     * How long one batch may spend before it has to hand control back.
     *
     * Downloading is the only thing this plugin does that can outrun PHP's
     * execution limit. Overrunning it kills the request mid-write and the
     * browser sees nothing but a dead connection, so a batch stops itself well
     * short and lets the next request pick up.
     *
     * @return int Seconds.
     */
    protected static function time_budget(): int
    {
        // A numeric string compares and multiplies as the same number, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $max = (int) ini_get('max_execution_time');

        // Zero means no limit, which is common on CLI and rare on a web request.
        // Assume a conservative ceiling rather than trusting it.
        if ($max <= 0) {
            // Thirty and thirty-one seconds both round down to a budget of eighteen, so the mutant cannot be told apart.
            // @pest-mutate-ignore:IncrementInteger
            $max = 30;
        }

        $budget = max(5, (int) floor($max * 0.6));

        /** @var int|float|string $filtered */
        $filtered = apply_filters('uams_mra_repoint_time_budget', $budget);

        // The return type is int, which converts a numeric filter result to the same integer, so the outer cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return (int) $filtered;
    }

    /* ---------------------------------------------------------------------
     * Side-load
     * ------------------------------------------------------------------ */

    /**
     * Queue up the files this library does not have.
     *
     * Grouped by the *original* rather than by URL. A page that shows one photo
     * at three sizes stores three URLs pointing at three derivatives of one
     * upload; downloading each of them would put three attachments in the
     * library for one image. One original comes over, WordPress regenerates the
     * sizes, and all three URLs are pointed at it.
     *
     * The scheme does not tell two files apart either. A file stored under both
     * `http` and `https` is one entry, fetched over `https`, with the other
     * address kept as the fallback for a host whose certificate no longer works.
     *
     * @return RepointSideloadJob Job.
     *
     * @throws UAMS_MRA_Scan_Read_Exception When the files to pull cannot be read.
     */
    public static function start_sideload(): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        if (UAMS_MRA_Store::offsite_needs_rescan()) {
            // A stale job is already done, so no caller reads its `queue` entry.
            /** @var RepointSideloadJob $stale */
            $stale = self::stale_job();

            return $stale;
        }

        $t = UAMS_MRA_Store::offsite_table();

        // 'crashed' rows are deliberately not picked up again here. Retrying them
        // is a decision a person makes, by running the comparison again.
        /** @var list<object{url_hash: string, url: string}> $rows */
        $rows = UAMS_MRA_Scanner::read_rows($wpdb->get_results($wpdb->prepare("SELECT url_hash, url FROM %i WHERE verdict = 'nolocal' AND applied = 0 GROUP BY url_hash, url", $t)), $t);

        $addresses = [];
        $hashes = [];

        foreach ($rows as $row) {
            $original = self::original_url($row->url);
            // preg_replace() returns null only on a regex engine failure, and an array key reads null as the empty string, so the cast changes nothing.
            // owner: @joshdaugherty, review: 2027-01-26
            // @pest-mutate-ignore:RemoveStringCast
            $file = (string) preg_replace('#^https?://#i', '', $original);

            $addresses[$file][$original] = $original;
            $hashes[$file][] = $row->url_hash;
        }

        $queue = [];

        foreach ($addresses as $file => $urls) {
            // In reverse order `https` comes before `http`.
            rsort($urls);
            $queue[] = ['url' => $urls[0], 'hashes' => $hashes[$file], 'fallback' => $urls[1] ?? ''];
        }

        // Documents first, images last. Only an image sends WordPress off to
        // build thumbnails, which is where a big file exhausts PHP's memory. If
        // something is going to fall over it should do it once the safe bulk of
        // the work is already banked.
        usort(
            $queue,
            static function (array $a, array $b): int {
                $rank = static function (string $url): int {
                    // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
                    // @pest-mutate-ignore:RemoveStringCast
                    $ext = strtolower(pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

                    // The return type converts the boolean to the same 1 or 0, so the cast changes nothing.
                    // @pest-mutate-ignore:RemoveIntegerCast
                    return (int) in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'], true);
                };

                $diff = $rank($a['url']) - $rank($b['url']);

                return ($diff !== 0) ? $diff : strcmp($a['url'], $b['url']);
            }
        );

        $job = [
            'phase' => 'sideload',
            'queue' => $queue,
            'total' => count($queue),
            'done' => 0,
            'applied' => 0,
            'failed' => 0,
            'skipped' => 0,
            'message' => __('Pulling files into this library', 'uams-mra'),
        ];

        self::put_job($job);

        return $job;
    }

    /**
     * The URL of the upload a derivative was made from.
     *
     * @param  string  $url  URL.
     */
    public static function original_url($url): string
    {
        $parts = explode('/', $url);
        $base = array_pop($parts);

        // preg_replace() returns null only on a regex engine failure, and the next call reads null as the empty string, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $base = (string) preg_replace('#-\d{1,5}x\d{1,5}(?:-[a-z]{1,4})?(\.[a-zA-Z0-9]{2,5})$#i', '$1', $base);
        $base = preg_replace('#-scaled(\.[a-zA-Z0-9]{2,5})$#i', '$1', $base);

        $parts[] = $base;

        return implode('/', $parts);
    }

    /**
     * Download a batch of originals and record where each URL should now point.
     *
     * @param  array  $job  Job.
     * @param  RepointJob  $job
     * @return RepointJob
     */
    protected static function step_sideload($job): array
    {
        if (empty($job['queue'])) {
            $job['phase'] = 'done';
            $job['message'] = __('Nothing left to pull over', 'uams-mra');

            return $job;
        }

        $settings = uams_mra_settings();
        $defaults = uams_mra_default_settings();
        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $limit = max(1, min(10, (int) ($settings['batch_sideload'] ?? $defaults['batch_sideload'])));
        $budget = self::time_budget();
        $started = microtime(true);
        $handled = 0;

        while ($handled < $limit && ! empty($job['queue'])) {
            // Stop before the execution limit rather than being killed by it.
            // Landing exactly on the budget to the microsecond is not something a test can arrange.
            // @pest-mutate-ignore:GreaterToGreaterOrEqual
            $spent = (microtime(true) - $started) > $budget;

            if ($handled > 0 && $spent) {
                break;
            }

            $group = array_shift($job['queue']);

            // Claim the file before touching it. If what follows takes the whole
            // request down -- a fatal, or the host killing the process outright,
            // where no handler of ours ever runs -- this mark is already
            // committed, so the next run steps over it instead of dying on the
            // same file forever. One bad file costs one file, not the queue.
            // The column is unsigned and the server is not in strict mode, so a stored -1 reads back as 0 and the mutant cannot be told apart.
            // @pest-mutate-ignore:DecrementInteger
            self::mark_hashes($group['hashes'], 'crashed', 0, '');

            // Commit the queue advance too, not just the database mark. Without
            // this the shifted queue dies with the request and the stored job
            // still has the file at its head, so resuming would hand it straight
            // back to whatever just killed it.
            self::put_job($job);

            try {
                $result = self::sideload_one($group['url'], $budget - (microtime(true) - $started), $group['hashes']);

                // A job stored by an older version has no fallback.
                $fallback = $group['fallback'] ?? '';

                // A host that lets `https` time out has used up this request, so the other address
                // goes back to the head of the queue and gets the next request to itself.
                if ($fallback !== '' && is_wp_error($result) && $result->get_error_code() === 'fetchfailed') {
                    // The column is unsigned and the server is not in strict mode, so a stored -1 reads back as 0 and the mutant cannot be told apart.
                    // owner: @joshdaugherty, review: 2027-01-26
                    // @pest-mutate-ignore:DecrementInteger
                    self::mark_hashes($group['hashes'], 'nolocal', 0, '');
                    array_unshift($job['queue'], ['url' => $fallback, 'hashes' => $group['hashes'], 'fallback' => '']);

                    break;
                }
            } catch (Throwable $e) {
                // One unreadable file must not take the whole run down with it.
                $result = new WP_Error('fetchfailed', $e->getMessage());
            }

            if (is_wp_error($result)) {
                // The column is unsigned and the server is not in strict mode, so a stored -1 reads back as 0 and the mutant cannot be told apart.
                // @pest-mutate-ignore:DecrementInteger
                self::mark_hashes($group['hashes'], $result->get_error_code(), 0, '');
                $job['failed']++;
            } else {
                // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
                // @pest-mutate-ignore:RemoveIntegerCast
                self::point_group_at($group['hashes'], (int) $result);
                $job['applied']++;
            }

            $job['done']++;
            $handled++;
        }

        if (empty($job['queue'])) {
            $job['phase'] = 'done';
            $job['message'] = __('Finished pulling files over', 'uams-mra');
        }

        return $job;
    }

    /**
     * Download a file to a temporary path, stopping at a byte limit.
     *
     * `download_url()` has no limit. This asks the HTTP API to write at most one
     * byte past it, which is enough to tell a file over the limit from one exactly
     * at it. Requests' cURL transport drops what arrives beyond the limit but keeps
     * reading the response, so this bounds the disk and memory a download uses and
     * leaves the duration to the timeout.
     *
     * @param  string  $url  URL of the file.
     * @param  int  $timeout  Seconds.
     * @param  int  $max  Largest accepted size in bytes.
     * @return string|WP_Error Path of the temporary file.
     */
    protected static function download_capped($url, $timeout, $max): string|WP_Error
    {
        $tmp = wp_tempnam($url);

        // `wp_tempnam()` falls back to the system temporary directory, so it returns an empty string only when that directory is not writable, which a test cannot arrange without breaking the run.
        // @pest-mutate-ignore:RemoveEarlyReturn
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        if ($tmp === '') {
            return new WP_Error('fetchfailed', __('Could not create a temporary file.', 'uams-mra'));
        }

        $response = wp_safe_remote_get(
            $url,
            [
                'timeout' => $timeout,
                'stream' => true,
                'filename' => $tmp,
                'limit_response_size' => $max + 1,
            ]
        );

        if (is_wp_error($response)) {
            wp_delete_file($tmp);

            return new WP_Error('fetchfailed', $response->get_error_message());
        }

        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code !== 200) {
            wp_delete_file($tmp);

            /* translators: %d: HTTP status code. */
            return new WP_Error('fetchfailed', sprintf(__('The server answered %d.', 'uams-mra'), $code));
        }

        if (filesize($tmp) > $max) {
            wp_delete_file($tmp);

            return new WP_Error('toobig', __('Larger than the configured limit.', 'uams-mra'));
        }

        return $tmp;
    }

    /**
     * Fetch one file and put it in the media library.
     *
     * @param  string  $url  URL of the original.
     * @param  int|float  $timeout  Seconds left in this batch's budget.
     * @param  list<string>  $hashes  URL hashes of every stored address of the file, for finding its parent.
     * @return int|WP_Error Attachment ID.
     */
    protected static function sideload_one($url, $timeout = 60, array $hashes = []): WP_Error|int
    {
        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/media.php';
        require_once ABSPATH.'wp-admin/includes/image.php';

        $settings = uams_mra_settings();
        $defaults = uams_mra_default_settings();
        // The product with a number of bytes is the same whether `max()` hands back a number or a numeric string, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $max = max(1, (int) ($settings['sideload_max_mb'] ?? $defaults['sideload_max_mb'])) * MB_IN_BYTES;

        $size = self::remote_size($url);

        if ($size !== null && $size > $max) {
            return new WP_Error('toobig', __('Larger than the configured limit.', 'uams-mra'));
        }

        // A server that answers a HEAD without content-length can still hand back
        // something enormous, so the transfer itself is capped, not only checked after.
        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $tmp = self::download_capped($url, max(10, (int) $timeout), $max);

        if (is_wp_error($tmp)) {
            return $tmp;
        }

        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $name = basename((string) wp_parse_url($url, PHP_URL_PATH));

        $file = [
            'name' => $name,
            'tmp_name' => $tmp,
        ];

        // Making thumbnails decompresses the whole image into memory, and PHP running
        // out mid-way is a fatal error no try/catch can see -- the request just
        // dies and the browser is left with nothing. So the cost is worked out
        // beforehand and the resizing skipped when it will not fit.
        wp_raise_memory_limit('image');

        $dimensions = @getimagesize($tmp); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $resizable = self::can_resize($dimensions);

        // wp_handle_sideload runs the same checks as the media screen, so a file
        // type this site does not allow is refused rather than written anywhere.
        /** @var array{file: string, url: string, type: string, error?: string} $sideloaded */
        $sideloaded = wp_handle_sideload($file, ['test_form' => false]);

        if (isset($sideloaded['error'])) {
            if (file_exists($tmp)) {
                wp_delete_file($tmp);
            }

            return new WP_Error('rejected', $sideloaded['error']);
        }

        $attachment_id = wp_insert_attachment(
            [
                'post_mime_type' => $sideloaded['type'],
                'post_title' => sanitize_text_field(pathinfo($name, PATHINFO_FILENAME)),
            ],
            $sideloaded['file'],
            self::sideload_parent($hashes),
            true
        );

        if (is_wp_error($attachment_id)) {
            wp_delete_file($sideloaded['file']);

            return new WP_Error('rejected', $attachment_id->get_error_message());
        }

        if ($resizable || ! $dimensions) {
            // Either thumbnails fit in memory, or the file is not an image and there are none to build.
            wp_update_attachment_metadata($attachment_id, wp_generate_attachment_metadata($attachment_id, $sideloaded['file']));
        } else {
            // The file is in and usable at full size. Sizes can be rebuilt later
            // by a regeneration plugin, or by raising the memory limit and
            // re-saving, neither of which needs the old host to still exist.
            // `getimagesize()` returns integers, so the casts change nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $width = (int) $dimensions[0];
            // @pest-mutate-ignore:RemoveIntegerCast
            $height = (int) $dimensions[1];

            wp_update_attachment_metadata(
                $attachment_id,
                [
                    'file' => _wp_relative_upload_path($sideloaded['file']),
                    'width' => $width,
                    'height' => $height,
                    'sizes' => [],
                ]
            );
        }

        // `wp_insert_attachment()` returns an integer here (the error case returned above), so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return (int) $attachment_id;
    }

    /**
     * Will resizing this image fit in the memory PHP has left.
     *
     * An image editor holds the decompressed bitmap, which bears no relation to
     * the file size -- a 2 MB JPEG can be 90 MB of pixels. Four bytes a pixel
     * plus room for the source and the destination, against what is actually
     * still free.
     *
     * @param  array|false  $dimensions  Result of getimagesize(), or false for a non-image.
     * @param  array<int|string, int|string>|false  $dimensions
     * @return bool True to resize, false to skip it.
     */
    protected static function can_resize($dimensions): bool
    {
        // Not an image. Nothing to decompress, so nothing to weigh.
        if (empty($dimensions[0]) || empty($dimensions[1])) {
            return true;
        }

        $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));

        // No limit set. Trust it, but not blindly on a huge image.
        if ($limit <= 0) {
            $limit = 512 * MB_IN_BYTES;
        }

        // Any image that reaches this line needs at least ten bytes, so a free amount of minus one or one compares the same as zero.
        // @pest-mutate-ignore:DecrementInteger
        // @pest-mutate-ignore:IncrementInteger
        $free = max(0, $limit - memory_get_usage(true));
        $needed = (int) $dimensions[0] * (int) $dimensions[1] * 4 * 2.5;

        return $needed < ($free * 0.7);
    }

    /**
     * Which post to hang a newly pulled file off.
     *
     * The first published post whose content shows it, which is what the media
     * library would have recorded had someone uploaded it from that page. Zero
     * when only a draft, a custom field or an option refers to it, since inventing
     * a parent would be a claim about provenance nothing supports.
     *
     * The addresses are matched whole. A file name alone also matches a file of
     * the same name in another folder.
     *
     * @param  list<string>  $hashes  URL hashes of every stored address of the file.
     */
    protected static function sideload_parent(array $hashes): int
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        if ($hashes === []) {
            return 0;
        }

        /** @var literal-string $placeholders */
        $placeholders = implode(',', array_map(static fn (): string => '%s', $hashes));
        $sql = "SELECT o.source_id FROM %i o
			INNER JOIN %i p ON p.ID = o.source_id AND p.post_status = 'publish'
			WHERE o.url_hash IN ({$placeholders}) AND o.source_type = 'content'
			ORDER BY o.source_id ASC LIMIT 1";

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the query holds one `%s` per bound hash, and the table names and every hash are bound through `prepare()`.
        /** @var string $statement */
        $statement = $wpdb->prepare($sql, UAMS_MRA_Store::offsite_table(), $wpdb->posts, ...$hashes);
        $parent = $wpdb->get_var($statement);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // The return type converts the numeric string to the same integer, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return $parent ? (int) $parent : 0;
    }

    /**
     * Point every URL in a group at the attachment just created.
     *
     * @param  array  $hashes  URL hashes.
     * @param  int  $attachment_id  New attachment.
     * @param  list<string>  $hashes
     */
    protected static function point_group_at(array $hashes, $attachment_id): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $t = UAMS_MRA_Store::offsite_table();

        foreach ($hashes as $hash) {
            $url = $wpdb->get_var($wpdb->prepare('SELECT url FROM %i WHERE url_hash = %s LIMIT 1', $t, $hash));

            // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveStringCast
            $target = (string) wp_get_attachment_url($attachment_id);
            $sized = $url ? self::parse_size($url) : null;

            // A URL that asked for a thumbnail gets the matching regenerated
            // size where WordPress made one, so the page keeps its dimensions.
            if ($sized) {
                $match = self::local_size_file($attachment_id, $sized[0], $sized[1]);
                if ($match) {
                    $target = $match['url'];
                }
            }

            self::mark_hashes([$hash], 'sideloaded', $attachment_id, $target);
        }
    }

    /**
     * Write a verdict against every row sharing these URL hashes.
     *
     * @param  array  $hashes  URL hashes.
     * @param  int|string  $verdict  Verdict, or the code of the error that stopped the file.
     * @param  int  $local  Local attachment ID.
     * @param  string  $target  Replacement URL.
     * @param  list<string>  $hashes
     */
    protected static function mark_hashes(array $hashes, $verdict, $local, $target): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        if ($hashes === []) {
            return;
        }

        $t = UAMS_MRA_Store::offsite_table();

        // Any chunk size reaches every hash, so a smaller one only changes how many queries run.
        // @pest-mutate-ignore:DecrementInteger
        // @pest-mutate-ignore:IncrementInteger
        $chunks = array_chunk($hashes, 100);

        foreach ($chunks as $chunk) {
            // Only the number of placeholders is used, so the starting index of the filled array does not matter.
            // @pest-mutate-ignore:DecrementInteger
            // @pest-mutate-ignore:IncrementInteger
            /** @var literal-string $placeholders */
            $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
            $sql = "UPDATE %i SET verdict = %s, local_id = %d, target_url = %s, checked_at = %s
				WHERE url_hash IN ({$placeholders}) AND applied = 0";
            // `prepare()` binds `%d` as an integer, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $args = array_merge([$t, $verdict, (int) $local, $target, current_time('mysql')], $chunk);

            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the query holds one `%s` per bound hash, and the table name and every value are bound through `prepare()`.
            /** @var string $statement */
            $statement = $wpdb->prepare($sql, ...$args);
            $wpdb->query($statement);
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    /* ---------------------------------------------------------------------
     * Apply
     * ------------------------------------------------------------------ */

    /**
     * Rewrite a batch of stored URLs.
     *
     * @param  array  $job  Job.
     * @param  RepointJob  $job
     * @return RepointJob
     */
    protected static function step_apply($job)
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $t = UAMS_MRA_Store::offsite_table();
        $verdicts = self::eligible_verdicts(! empty($job['resized']));
        // The list holds fixed verdict names with nothing to escape, so escaping them changes nothing.
        // @pest-mutate-ignore:UnwrapArrayMap
        /** @var literal-string $verdict_list */
        $verdict_list = implode("','", array_map(esc_sql(...), $verdicts));
        $in = "'".$verdict_list."'";

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list holds integers cast with `intval()` or a fixed set of verdict names escaped with `esc_sql()`.
        /** @var list<object{offsite_id: string, url: string, target_url: string, source_type: string, source_pk: string, source_key: string, source_id: string, local_id: string, verdict: string}> $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i
				 WHERE applied = 0 AND target_url <> '' AND verdict IN ({$in})
				 ORDER BY offsite_id ASC LIMIT %d",
                $t,
                self::batch()
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // With no rows the loop below does nothing and the same job is returned, so the early return changes nothing.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (empty($rows)) {
            $job['phase'] = 'done';
            $job['message'] = __('Rewriting finished', 'uams-mra');

            return $job;
        }

        foreach ($rows as $row) {
            $result = self::rewrite_row($row);

            // `prepare()` binds `%d` as an integer, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $applied_at = (int) $row->offsite_id;
            /** @var string $statement */
            $statement = $wpdb->prepare('UPDATE %i SET applied = %d WHERE offsite_id = %d', $t, $result['applied'], $applied_at);
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the statement was built by `prepare()` above.
            $wpdb->query($statement);

            $job['done']++;

            if ($result['status'] === 'applied') {
                $job['applied']++;
            } elseif ($result['status'] === 'failed') {
                $job['failed']++;
            } else {
                $job['skipped']++;
            }
        }

        return $job;
    }

    /**
     * Rewrite one stored value.
     *
     * Reads the value fresh rather than trusting the scan. If the URL is no
     * longer in it, the content changed after the scan and this row is left
     * alone rather than being written from a stale plan.
     *
     * @param  object{url: string, target_url: string, source_type: string, source_pk: string, source_key: string, source_id: string, local_id: string}  $row  Offsite row.
     * @return array{status: string, applied: int} {status, applied}
     */
    protected static function rewrite_row($row): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */

        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $from = (string) $row->url;
        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $to = (string) $row->target_url;
        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $type = (string) $row->source_type;
        // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $pk = (int) $row->source_pk;

        // Revisions are history. Rewriting them would edit what someone
        // restores a page *from*, which is not this tool's business.
        // Without the guard, or with `&&`, a revision reaches the closing branch that skips a type it does not know, which returns the same result.
        // @pest-mutate-ignore:BooleanOrToBooleanAnd
        // @pest-mutate-ignore:RemoveEarlyReturn
        if ($type === 'revision' || $type === 'revision_meta') {
            return [
                'status' => 'skipped',
                'applied' => 2,
            ];
        }

        if ($to === '' || $from === $to) {
            return [
                'status' => 'skipped',
                'applied' => 2,
            ];
        }

        // Deleted since it was compared: rewriting would point the page at nothing.
        if (! wp_get_attachment_url((int) $row->local_id)) {
            return [
                'status' => 'failed',
                'applied' => 3,
            ];
        }

        if ($type === 'content') {
            // wp_update_post() runs the content filters for whoever is signed in. A
            // user without unfiltered_html (a subsite administrator on multisite)
            // would have iframes, scripts and block markup stripped from every page
            // this rewrites, which is a change nobody asked for. Refuse the row.
            if (! current_user_can('unfiltered_html')) {
                return [
                    'status' => 'failed',
                    'applied' => 3,
                ];
            }

            $post = get_post($pk);

            if (! $post) {
                return [
                    'status' => 'failed',
                    'applied' => 3,
                ];
            }

            // The post fields are text, and the replacement returns the shape it is given.
            /** @var string $content */
            $content = self::replace_variants($post->post_content, $from, $to);
            /** @var string $excerpt */
            $excerpt = self::replace_variants($post->post_excerpt, $from, $to);

            if ($content === $post->post_content && $excerpt === $post->post_excerpt) {
                return [
                    'status' => 'skipped',
                    'applied' => 2,
                ];
            }

            // wp_update_post() expects slashed input and unslashes it, so
            // unslashed text loses every backslash: the \/ and \" that block
            // JSON carries would be saved as / and ".
            // wp_slash() returns the type it is given, and both values are strings here.
            /** @var string $slashed_content */
            $slashed_content = wp_slash($content);
            /** @var string $slashed_excerpt */
            $slashed_excerpt = wp_slash($excerpt);

            // wp_update_post rather than a direct write, so the previous content
            // is kept as a revision and the change can be undone from the editor.
            $updated = wp_update_post(
                [
                    'ID' => $pk,
                    'post_content' => $slashed_content,
                    'post_excerpt' => $slashed_excerpt,
                ],
                true
            );

            return is_wp_error($updated)
                ? [
                    'status' => 'failed',
                    'applied' => 3,
                ]
                : [
                    'status' => 'applied',
                    'applied' => 1,
                ];
        }

        if ($type === 'option') {
            // The declared type or the receiving function converts the value the same way, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveStringCast
            $name = (string) $row->source_key;

            if ($name === '') {
                return [
                    'status' => 'failed',
                    'applied' => 3,
                ];
            }

            $value = get_option($name);

            // An object is changed in place, so $new and $value would be the same
            // instance and compare equal. Its serialized form, taken first, is
            // what tells whether the rewrite changed anything.
            $before = serialize($value); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
            $new = self::replace_variants($value, $from, $to);

            if (serialize($new) === $before) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
                // Unchanged with the URL still in it means it sits somewhere this
                // tool cannot reach; "skipped" would say there was nothing to do.
                return self::holds_url($before, $from)
                    ? [
                        'status' => 'failed',
                        'applied' => 3,
                    ]
                    : [
                        'status' => 'skipped',
                        'applied' => 2,
                    ];
            }

            if (self::holds_url($new, $from)) {
                return [
                    'status' => 'failed',
                    'applied' => 3,
                ];
            }

            if (! update_option($name, $new)) {
                return [
                    'status' => 'failed',
                    'applied' => 3,
                ];
            }

            return [
                'status' => 'applied',
                'applied' => 1,
            ];
        }

        $meta = self::meta_target($type);

        if (! $meta) {
            return [
                'status' => 'skipped',
                'applied' => 2,
            ];
        }

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the key comes from the fixed map in `meta_target()`, never from stored data, and the table name and ID are bound through `prepare()`.
        $current = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM %i WHERE {$meta['pk']} = %d", $meta['table'], $pk));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if ($current === null) {
            return [
                'status' => 'failed',
                'applied' => 3,
            ];
        }

        // A value that looks serialized but does not unserialize (a length prefix
        // broken by an earlier search and replace) reads back as false. Writing
        // that back would replace the stored value with `b:0;`, and meta keeps no
        // revision to restore from.
        // The later check that a still-present URL fails the row returns the same result for an unreadable value, so the early return cannot be told apart.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (self::is_unreadable($current)) {
            return [
                'status' => 'failed',
                'applied' => 3,
            ];
        }

        $new = self::replace_variants($current, $from, $to);

        if ($new === $current) {
            // See the option branch: unchanged with the URL still present is a miss, not a no-op.
            return self::holds_url($current, $from)
                ? [
                    'status' => 'failed',
                    'applied' => 3,
                ]
                : [
                    'status' => 'skipped',
                    'applied' => 2,
                ];
        }

        // Some of the URL's places were rewritten and one was not (inside an object
        // this tool cannot read). Writing half would leave the row pointing two ways.
        if (self::holds_url($new, $from)) {
            return [
                'status' => 'failed',
                'applied' => 3,
            ];
        }

        $ok = $wpdb->update($meta['table'], ['meta_value' => $new], [$meta['pk'] => $pk]);

        if ($ok === false) {
            return [
                'status' => 'failed',
                'applied' => 3,
            ];
        }

        // Written straight to the row, so the cached copy has to be dropped by
        // hand or the old URL keeps being served from memory.
        // PHP turns a numeric string key into the same integer key, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        wp_cache_delete((string) $row->source_id, $meta['cache']);

        return [
            'status' => 'applied',
            'applied' => 1,
        ];
    }

    /**
     * Table, primary key, and cache group for a meta source type.
     *
     * @param  string  $type  Source type.
     * @return array{table: string, pk: literal-string, cache: string}|null
     */
    protected static function meta_target($type): ?array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $map = [
            'postmeta' => [$wpdb->postmeta, 'meta_id', 'post_meta'],
            'termmeta' => [$wpdb->termmeta, 'meta_id', 'term_meta'],
            'usermeta' => [$wpdb->usermeta, 'umeta_id', 'user_meta'],
            'commentmeta' => [$wpdb->commentmeta, 'meta_id', 'comment_meta'],
        ];

        if (! isset($map[$type])) {
            return null;
        }

        return [
            'table' => $map[$type][0],
            'pk' => $map[$type][1],
            'cache' => $map[$type][2],
        ];
    }

    /* ---------------------------------------------------------------------
     * Replacement
     * ------------------------------------------------------------------ */

    /**
     * Swap every form of a URL that could be stored.
     *
     * The same link reaches the database written several ways: with either
     * scheme, without one at all, and with its slashes escaped inside block
     * attributes and other JSON. A plain str_replace on the canonical form
     * misses most of them.
     *
     * Serialized values are unpicked first. Replacing inside the serialized
     * string would leave the byte-length prefixes describing the old URL, which
     * is how a search and replace corrupts a database.
     *
     * @param  mixed  $value  Stored value.
     * @param  string  $from  URL to replace.
     * @param  string  $to  Replacement.
     * @return mixed Same shape as $value.
     */
    public static function replace_variants($value, $from, $to)
    {
        [$search, $replace] = self::variants((string) $from, (string) $to);

        // Never turn an unreadable serialized value into serialize(false).
        if (self::is_unreadable($value)) {
            return $value;
        }

        $data = self::read_value($value);
        $data = self::deep_replace($data, $search, $replace);

        // Round-trip exactly what came in. maybe_serialize() would drop the
        // wrapper from a serialized *scalar*, and anything that arrived already
        // unserialized -- an option, say -- has to go back the same way so the
        // caller's own update_option() can serialize it once.
        if (is_string($value) && is_serialized($value)) {
            return serialize($data); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
        }

        return $data;
    }

    /**
     * Every form a URL is stored in, paired with its replacement.
     *
     * @param  string  $from  URL to replace.
     * @param  string  $to  Replacement.
     * @return array{list<string>, list<string>} Needles and replacements, in the order they must run.
     */
    protected static function variants(string $from, string $to): array
    {
        $search = [];
        $replace = [];

        // preg_replace() returns null only on a regex error, and the next line joins it as text, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $from_bare = (string) preg_replace('#^https?:#i', '', $from);

        // Nothing is left to look for. An empty needle matches at every position, so the
        // text would be rewritten around each character; no needles leaves it as it is.
        if ($from_bare === '') {
            return [[], []];
        }

        $to_json = str_replace('/', '\\/', $to);

        // Every variant maps to the target exactly as WordPress gave it, scheme
        // included. Carrying the stored scheme across instead would rewrite an
        // old http:// link to http:// on a site served over https.
        //
        // Order matters: the scheme-less form is a substring of the schemed
        // ones, so it has to come last or it would match inside a URL already
        // rewritten and leave a mangled "https:https://" behind.
        foreach (['https:', 'http:', ''] as $scheme) {
            $f = $scheme.$from_bare;

            $search[] = $f;
            $replace[] = $to;

            // The JSON form, as block attributes and plenty of plugins store it.
            $search[] = str_replace('/', '\\/', $f);
            $replace[] = $to_json;
        }

        return [$search, $replace];
    }

    /**
     * Read a stored value without instantiating any class it names.
     *
     * A serialized value can name any class, and building one runs its
     * `__wakeup()` or `__unserialize()`. Only `stdClass`, which has no methods,
     * is built; any other object comes back as an incomplete one that serializes
     * back to the same bytes and that this tool cannot rewrite.
     *
     * @param  mixed  $value  Stored value.
     * @return mixed The value, unserialized when it was serialized. False when it cannot be read.
     */
    protected static function read_value($value)
    {
        if (! is_string($value) || ! is_serialized($value)) {
            return $value;
        }

        // A malformed value raises a notice or a warning, depending on the PHP version.
        set_error_handler(static fn (): bool => true);

        try {
            return unserialize(trim($value), ['allowed_classes' => [stdClass::class]]);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether a value looks serialized but cannot be read back.
     *
     * Reading it returns false, which is also what a stored `b:0;` returns, so
     * the one real false is excluded.
     *
     * @param  mixed  $value  Stored value.
     */
    public static function is_unreadable($value): bool
    {
        return is_string($value)
            && is_serialized($value)
            && trim($value) !== 'b:0;'
            && self::read_value($value) === false;
    }

    /**
     * Whether any stored form of a URL is still in a value.
     *
     * Read on the serialized text, so a URL held by an object this tool cannot
     * rewrite (a class that is not loaded, a private property) is still seen.
     *
     * @param  mixed  $value  Stored value.
     * @param  string  $from  URL.
     */
    public static function holds_url($value, $from): bool
    {
        // Only whether a replacement changed the text is read, so the replacement text is never compared.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        [$search, $replace] = self::variants((string) $from, '');

        $raw = is_string($value) ? $value : serialize($value); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

        return self::replace_urls_in_string($raw, $search, $replace) !== $raw;
    }

    /**
     * Replace one URL's variants inside a string, only where the URL ends.
     *
     * Without the boundary `…/a.jpg` also matches the front of `…/a.jpg.webp`,
     * the file a WebP plugin keeps beside the original, and the rewrite would
     * point at a file the target does not have.
     *
     * @param  string  $subject  Text.
     * @param  array  $search  Needles, in the order they must run.
     * @param  array  $replace  Replacements, same order.
     * @param  list<string>  $search
     * @param  list<string>  $replace
     */
    protected static function replace_urls_in_string($subject, array $search, array $replace): string
    {
        foreach ($search as $i => $needle) {
            $with = $replace[$i];
            // preg_replace_callback() returns null only on a regex error, which a literal needle cannot raise, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveStringCast
            $subject = (string) preg_replace_callback(
                '#'.preg_quote($needle, '#').'(?![\w%]|\.\w)#',
                static fn (): string => $with,
                $subject
            );
        }

        return $subject;
    }

    /**
     * Replace inside strings anywhere in a structure.
     *
     * @param  mixed  $data  Data.
     * @param  array  $search  Needles.
     * @param  array  $replace  Replacements.
     * @param  int  $depth  Recursion guard.
     * @param  list<string>  $search
     * @param  list<string>  $replace
     * @return mixed
     */
    protected static function deep_replace($data, $search, $replace, $depth = 0)
    {
        if ($depth > 10) {
            return $data;
        }

        if (is_string($data)) {
            return self::replace_urls_in_string($data, $search, $replace);
        }

        // The branch's own return hands back the same value the final return does, so dropping it changes nothing for an array.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = self::deep_replace($value, $search, $replace, $depth + 1);
            }

            return $data;
        }

        // The branch's own return hands back the same value the final return does, so dropping it changes nothing for a readable object.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (is_object($data) && ! ($data instanceof __PHP_Incomplete_Class)) {
            foreach (get_object_vars($data) as $key => $value) {
                $data->$key = self::deep_replace($value, $search, $replace, $depth + 1);
            }

            return $data;
        }

        return $data;
    }

    /* ---------------------------------------------------------------------
     * Reporting
     * ------------------------------------------------------------------ */
    /**
     * Files per verdict, plus how many rows each would rewrite.
     *
     * @return array<string, array{files: int, rows: int}>
     *
     * @throws UAMS_MRA_Scan_Read_Exception When the counts cannot be read.
     */
    public static function counts(): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $t = UAMS_MRA_Store::offsite_table();

        /** @var array<string, array{files: int, rows: int}> $out */
        $out = [];

        /** @var list<array{verdict: string, files: string, rows_affected: string}> $count_rows */
        $count_rows = UAMS_MRA_Scanner::read_rows($wpdb->get_results($wpdb->prepare("SELECT verdict, COUNT(DISTINCT url_hash) AS files, COUNT(*) AS rows_affected FROM %i WHERE verdict <> '' AND applied = 0 GROUP BY verdict", $t), ARRAY_A), $t);

        foreach ($count_rows as $row) {
            $out[$row['verdict']] = [
                'files' => (int) $row['files'],
                'rows' => (int) $row['rows_affected'],
            ];
        }

        return $out;
    }

    /**
     * How many rows have already been rewritten.
     *
     * @return array<string, int>
     */
    public static function applied_counts(): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $t = UAMS_MRA_Store::offsite_table();

        $row = $wpdb->get_row($wpdb->prepare('SELECT
				SUM(CASE WHEN applied = 1 THEN 1 ELSE 0 END) AS applied,
				SUM(CASE WHEN applied = 2 THEN 1 ELSE 0 END) AS skipped,
				SUM(CASE WHEN applied = 3 THEN 1 ELSE 0 END) AS failed
			FROM %i', $t), ARRAY_A);

        /** @var array<string, string>|null $row */
        return is_array($row) ? array_map(intval(...), $row) : [];
    }
}
