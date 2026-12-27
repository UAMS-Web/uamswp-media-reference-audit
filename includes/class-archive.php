<?php

/**
 * Zipping a working set before it is deleted.
 *
 * Deleting media is permanent and removes every generated size, so the archive
 * exists to make the decision reversible: build the zip, download it, then
 * delete. If someone turns out to have needed a file, it came back from the zip
 * rather than from a database restore.
 *
 * Built in batches over AJAX for the same reason the scan is -- a 165 MB
 * selection will not zip inside one request on shared hosting -- and split into
 * parts, so a failed download costs one part rather than the whole archive.
 * Each part closes cleanly at the end of every step, so an interrupted job
 * leaves valid zips rather than a truncated one.
 *
 * Only the originals go in, not the generated sizes: WordPress can rebuild
 * those, and on a library that is mostly PDFs and video they would be dead
 * weight. An image WordPress scaled down, turned upright or converted has two
 * originals, the copy the site uses and the upload it was made from, and one
 * edited in the media library keeps the file from before the first edit. Deleting
 * the attachment removes them all. The manifest carries what a restore needs.
 */
defined('ABSPATH') || exit;

/**
 * Builds, serves, and cleans up zip archives of a working set.
 *
 * @phpstan-type ArchivePart array{part: int, name: string, bytes: int, files: int}
 * @phpstan-type ArchiveJob array{id: string, dir: string, ids: list<int>, cursor: int, part: int, parts: array<int, ArchivePart>, files: int, bytes: int, skipped: list<int>, created: int, done: bool}
 */
class UAMS_MRA_Archive
{
    /**
     * User meta holding the current job.
     */
    const META_KEY = '_uams_mra_archive';

    /**
     * Directory under uploads that holds every job.
     */
    const DIR = 'uams-mra-archives';

    /**
     * Hook name for the cleanup event.
     */
    const CLEANUP_HOOK = 'uams_mra_cleanup_archives';

    /**
     * How long a finished archive survives before cleanup removes it.
     */
    const TTL = DAY_IN_SECONDS;

    /**
     * Is zipping possible on this host.
     */
    public static function available(): bool
    {
        return class_exists('ZipArchive');
    }

    /**
     * Largest a single part may grow.
     *
     * @return int Bytes.
     */
    public static function part_max_bytes(): int
    {
        /** @var int|float|string $bytes */
        $bytes = apply_filters('uams_mra_archive_part_bytes', 200 * MB_IN_BYTES);

        // The `int` return type reads a numeric string as the number, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return (int) $bytes;
    }

    /**
     * Work budget for one AJAX step.
     *
     * @return array<string, int> {bytes, files}
     */
    public static function step_budget(): array
    {
        /** @var array<string, int> $budget */
        $budget = (array) apply_filters(
            'uams_mra_archive_step_budget',
            [
                'bytes' => 48 * MB_IN_BYTES,
                'files' => 25,
            ]
        );

        return $budget;
    }

    /* ---------------------------------------------------------------------
     * Job state
     * ------------------------------------------------------------------ */
    /**
     * Read the current job.
     *
     * @return ArchiveJob|null
     */
    public static function get_job(): ?array
    {
        $job = get_user_meta(get_current_user_id(), self::META_KEY, true);

        if (! is_array($job) || empty($job['id'])) {
            return null;
        }

        // The option holds what `put_job()` stored, which is a job.
        /** @var ArchiveJob $job */
        return $job;
    }

    /**
     * Store the current job.
     *
     * @param  array  $job  Job.
     * @param  ArchiveJob  $job
     */
    protected static function put_job(array $job): void
    {
        update_user_meta(get_current_user_id(), self::META_KEY, $job);
    }

    /**
     * Throw away the current job and its files.
     */
    public static function discard(): void
    {
        $job = self::get_job();

        if ($job && ! empty($job['dir'])) {
            self::rmdir($job['dir']);
        }

        delete_user_meta(get_current_user_id(), self::META_KEY);
    }

    /**
     * Begin a job for a set of attachments.
     *
     * @param  array  $ids  Attachment IDs.
     * @param  array<int, int|string>  $ids
     * @return ArchiveJob|WP_Error The job.
     */
    public static function start(array $ids): WP_Error|array
    {
        // Reached only on a host without ZipArchive, which no test host has, so no test can take this branch.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (! self::available()) {
            return new WP_Error(
                'uams_mra_no_zip',
                __('This server has no ZipArchive support, so the plugin cannot build an archive here. Delete without one only if you have a backup.', 'uams-mra')
            );
        }

        self::discard();

        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids))));

        if ($ids === []) {
            return new WP_Error('uams_mra_empty', __('Nothing is selected, so there is nothing to archive.', 'uams-mra'));
        }

        $id = wp_generate_password(20, false, false);
        $dir = self::base_dir().'/'.$id;

        if (! wp_mkdir_p($dir)) {
            return new WP_Error('uams_mra_mkdir', __('Could not create the archive folder inside uploads. Check the folder is writable.', 'uams-mra'));
        }

        self::protect(self::base_dir());

        $job = [
            'id' => $id,
            'dir' => $dir,
            'ids' => $ids,
            'cursor' => 0,
            'part' => 1,
            'parts' => [],
            'files' => 0,
            'bytes' => 0,
            'skipped' => [],
            'created' => time(),
            'done' => false,
        ];

        self::put_job($job);

        return $job;
    }

    /**
     * Add the next batch of files to the archive.
     *
     * @return ArchiveJob|WP_Error The job.
     */
    public static function step(): WP_Error|array
    {
        $job = self::get_job();

        if (! $job) {
            return new WP_Error('uams_mra_no_job', __('No archive is being built.', 'uams-mra'));
        }

        if (! empty($job['done'])) {
            return $job;
        }

        $budget = self::step_budget();
        // A numeric string compares with a count as its number, so each cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $max_files = (int) $budget['files'];
        // @pest-mutate-ignore:RemoveIntegerCast
        $max_bytes = (int) $budget['bytes'];
        $part_max = self::part_max_bytes();
        $spent = 0;
        $added = 0;
        $part_full = false;
        $part_path = self::part_path($job, $job['part']);

        $zip = new ZipArchive;
        if ($zip->open($part_path, ZipArchive::CREATE) !== true) {
            return new WP_Error('uams_mra_zip_open', __('Could not open the archive file for writing.', 'uams-mra'));
        }

        $manifest = self::read_manifest($job, $job['part']);

        // An open zip does not grow on disk until close(), so the running total
        // is tracked here. Reading filesize() inside the loop would report the
        // size as of the previous step and let the part sail past the cap.
        $part_bytes = self::part_bytes($job, $job['part']);

        while ($job['cursor'] < count($job['ids'])) {
            if ($added >= $max_files || $spent >= $max_bytes) {
                break;
            }

            // The ids were made integers when the job started, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $id = (int) $job['ids'][$job['cursor']];
            $files = self::files_of($id);

            if ($files === []) {
                $job['skipped'][] = $id;
                $job['cursor']++;

                continue;
            }

            // Start a new part rather than push this one past the cap -- unless
            // the part is empty, in which case a single oversized file has to go
            // somewhere and this is the only part that will take it. An image and
            // its full-size upload are weighed together, so they share a part.
            if ($part_bytes + array_sum($files) > $part_max && $manifest) {
                $part_full = true;
                break;
            }

            foreach ($files as $path => $size) {
                $local = self::local_name($id, $path);

                if (! $zip->addFile($path, $local)) {
                    $job['skipped'][] = $id;
                    $job['cursor']++;

                    continue 2;
                }

                // These formats are already compressed; deflating them again buys
                // nothing and costs the time budget.
                if (method_exists($zip, 'setCompressionName') && self::is_precompressed($path)) {
                    $zip->setCompressionName($local, ZipArchive::CM_STORE);
                }

                $manifest[] = self::manifest_row($id, $local, $size);

                $spent += $size;
                $part_bytes += $size;
                $job['bytes'] += $size;
            }

            $added += 1;
            $job['files'] += 1;
            $job['cursor']++;
        }

        self::write_manifest($zip, $manifest);
        $zip->close();

        self::record_part($job, $job['part'], count($manifest));

        $exhausted = $job['cursor'] >= count($job['ids']);

        // Roll to a new part only when THIS part refused a file. Testing the
        // part's size instead would stall: a 190 MB part that cannot fit a 20 MB
        // file is still under a 200 MB cap, so every later step would reopen it,
        // refuse the same file, and make no progress.
        if (! $exhausted && $part_full) {
            $job['part']++;
        }

        $job['done'] = $exhausted;

        self::put_job($job);

        return $job;
    }

    /* ---------------------------------------------------------------------
     * Parts
     * ------------------------------------------------------------------ */
    /**
     * Absolute path of one part.
     *
     * @param  array  $job  Job.
     * @param  int  $part  Part number.
     * @param  ArchiveJob  $job
     */
    protected static function part_path(array $job, $part): string
    {
        return $job['dir'].'/'.self::part_name($part);
    }

    /**
     * Filename of one part.
     *
     * @param  int  $part  Part number.
     */
    public static function part_name($part): string
    {
        $host = sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST));

        // `%d` reads the number out of a string itself, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return sprintf('uams-media-%s-part-%d.zip', $host, (int) $part);
    }

    /**
     * Size of one part on disk.
     *
     * @param  array  $job  Job.
     * @param  int  $part  Part number.
     * @param  ArchiveJob  $job
     * @return int Bytes.
     */
    protected static function part_bytes(array $job, $part): int
    {
        $path = self::part_path($job, $part);

        return file_exists($path) ? (int) filesize($path) : 0;
    }

    /**
     * Note a part's current size and contents on the job.
     *
     * @param  array  $job  Job, by reference.
     * @param  int  $part  Part number.
     * @param  int  $files  File count.
     * @param  ArchiveJob  $job
     */
    protected static function record_part(array &$job, $part, $files): void
    {
        // Callers pass the job's own integers, so each cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $part = (int) $part;
        // @pest-mutate-ignore:RemoveIntegerCast
        $files = (int) $files;

        $job['parts'][$part] = [
            'part' => $part,
            'name' => self::part_name($part),
            'bytes' => self::part_bytes($job, $part),
            'files' => $files,
        ];

        ksort($job['parts']);
    }

    /**
     * The files of an attachment that WordPress cannot rebuild, with their sizes.
     *
     * The attached file, for an image that WordPress scaled down, turned upright
     * or converted the upload it was made from, and for an edited image the file
     * from before its first edit. A file that is not on disk is left out, so an
     * attachment with none of them on disk gives an empty list.
     *
     * @param  int  $id  Attachment ID.
     * @return array<string, int> Absolute path => bytes.
     */
    protected static function files_of($id): array
    {
        $files = [];

        $attached = get_attached_file($id);
        $paths = [$attached, wp_get_original_image_path($id)];

        // The media library's editor keeps the file from before the first edit, for **Restore image**.
        /** @var array{full-orig?: array{file?: string}}|string $backups */
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);

        if ($attached && is_array($backups) && ! empty($backups['full-orig']['file'])) {
            $paths[] = path_join(dirname($attached), basename($backups['full-orig']['file']));
        }

        // Paths that name one file, as they do for an image never scaled or edited, list it once.
        foreach ($paths as $path) {
            if ($path && file_exists($path)) {
                // The file exists, so `filesize()` returns an integer already.
                // owner: @joshdaugherty, review: 2027-01-26
                // @pest-mutate-ignore:RemoveIntegerCast
                $files[$path] = (int) filesize($path);
            }
        }

        return $files;
    }

    /**
     * Path inside the zip, mirroring the uploads layout.
     *
     * @param  int  $id  Attachment ID.
     * @param  string  $path  Absolute path.
     */
    protected static function local_name($id, $path): string
    {
        /** @var array{basedir: string} $uploads */
        $uploads = wp_get_upload_dir();
        $base = (string) trailingslashit($uploads['basedir']);
        $compared = $path;

        // On Windows a stored path and the uploads directory can use different
        // separators. Elsewhere a backslash is part of the file's name.
        if (DIRECTORY_SEPARATOR === '\\') {
            $base = wp_normalize_path($base);
            $compared = wp_normalize_path($path);
        }

        if (str_starts_with($compared, $base)) {
            return substr($compared, strlen($base));
        }

        return $id.'-'.basename($path);
    }

    /**
     * Is this format already compressed.
     *
     * @param  string  $path  File path.
     */
    protected static function is_precompressed($path): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array(
            $ext,
            ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp4', 'mov', 'mp3', 'zip', 'pdf', 'docx', 'pptx', 'xlsx'],
            true
        );
    }

    /* ---------------------------------------------------------------------
     * Manifest
     * ------------------------------------------------------------------ */
    /**
     * One manifest line.
     *
     * @param  int  $id  Attachment ID.
     * @param  string  $local  Path inside the zip.
     * @param  int  $size  Bytes.
     * @return list<int|string|null>
     */
    protected static function manifest_row($id, $local, $size): array
    {
        $post = get_post($id);
        $mark = UAMS_MRA_Triage::get($id);
        /** @var scalar|null $alt */
        $alt = get_post_meta($id, '_wp_attachment_image_alt', true);

        // The row is written out as CSV text, where an integer and its string read the same.
        // @pest-mutate-ignore:RemoveIntegerCast
        return [
            $id,
            $local,
            $size,
            $post ? $post->post_title : '',
            $post ? $post->post_mime_type : '',
            $post ? $post->post_date : '',
            $post ? (int) $post->post_parent : 0,
            (string) $alt,
            $mark['d'],
            $mark['n'],
        ];
    }

    /**
     * Read back the manifest already inside a part.
     *
     * @param  array  $job  Job.
     * @param  int  $part  Part number.
     * @param  ArchiveJob  $job
     * @return list<list<string|null>> Rows.
     */
    protected static function read_manifest(array $job, $part): array
    {
        $path = self::part_path($job, $part);

        // A part that does not exist cannot be opened, so the open below returns the same empty list.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (! file_exists($path)) {
            return [];
        }

        $zip = new ZipArchive;
        // `step()` opened this same part a moment ago, so a part that opens there opens here.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if ($zip->open($path) !== true) {
            return [];
        }

        $csv = $zip->getFromName('manifest.csv');
        $zip->close();

        // An absent manifest reads as no lines, and the loop below skips the first line anyway.
        // @pest-mutate-ignore:RemoveEarlyReturn
        if (! $csv) {
            return [];
        }

        $rows = [];
        /** @var list<string> $lines */
        $lines = preg_split('#\r\n|\n#', trim($csv));

        // `preg_split()` fails only on a broken pattern, so the array cast changes nothing.
        // @pest-mutate-ignore:RemoveArrayCast
        foreach ((array) $lines as $i => $line) {
            // Every element is already a string.
            // @pest-mutate-ignore:RemoveStringCast
            if ($i === 0 || trim((string) $line) === '') {
                continue; // Header.
            }

            $rows[] = str_getcsv($line, ',', '"', '');
        }

        return $rows;
    }

    /**
     * Write the manifest into an open zip.
     *
     * @param  ZipArchive  $zip  Open archive.
     * @param  array  $rows  Manifest rows.
     * @param  list<list<int|string|null>>  $rows
     */
    protected static function write_manifest($zip, array $rows): void
    {
        /** @var resource $out */
        $out = fopen('php://temp', 'r+'); // phpcs:ignore WordPress.WP.AlternativeFunctions

        $header = ['attachment_id', 'path_in_zip', 'bytes', 'title', 'mime', 'uploaded', 'parent_id', 'alt_text', 'decision', 'note'];

        // $escape is passed explicitly: PHP 8.4 deprecates leaving it out and
        // PHP 9 changes its default. '' is the RFC 4180 behavior and is
        // accepted back to PHP 7.0. Left implicit, the deprecation notice
        // prints into the AJAX response and breaks the JSON the progress bar
        // reads -- the archive would look like it failed when it had not.
        fputcsv($out, $header, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($out, $row, ',', '"', '');
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions

        $zip->addFromString('manifest.csv', $csv);
    }

    /* ---------------------------------------------------------------------
     * Storage
     * ------------------------------------------------------------------ */
    /**
     * Directory holding every job.
     */
    public static function base_dir(): string
    {
        /** @var array{basedir: string} $uploads */
        $uploads = wp_get_upload_dir();

        return trailingslashit($uploads['basedir']).self::DIR;
    }

    /**
     * Keep the archive folder off the web.
     *
     * Archives are served through admin-post.php behind a capability check, so
     * nothing here should ever answer a direct request. Belt and braces: hosts
     * that ignore .htaccess still get an index.php, and the job folder name is
     * unguessable.
     *
     * @param  string  $dir  Directory.
     */
    protected static function protect($dir): void
    {
        if (! file_exists($dir.'/.htaccess')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions
            @file_put_contents($dir.'/.htaccess', "Order Deny,Allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n");
        }

        if (! file_exists($dir.'/index.php')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions
            @file_put_contents($dir.'/index.php', "<?php\n// Silence is golden.\n");
        }
    }

    /**
     * Remove a directory and everything in it.
     *
     * @param  string  $dir  Directory.
     */
    protected static function rmdir($dir): void
    {
        $base = self::base_dir();

        // Never walk outside the plugin's own folder.
        if (! $dir || ! str_starts_with($dir, $base) || $dir === $base) {
            return;
        }

        /** @var list<string> $items */
        $items = glob($dir.'/*');

        foreach ((array) $items as $item) {
            if (is_dir($item)) {
                self::rmdir($item);
            } else {
                wp_delete_file($item);
            }
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions
        @rmdir($dir);
    }

    /**
     * Remove every archive, regardless of age.
     *
     * Used on deactivation: leaving zips of deleted media in uploads after the
     * plugin is switched off is exactly the kind of thing nobody finds again.
     */
    public static function cleanup_all(): void
    {
        $base = self::base_dir();

        if (! is_dir($base)) {
            return;
        }

        /** @var list<string> $dirs */
        $dirs = glob($base.'/*', GLOB_ONLYDIR);

        // `glob()` returns false only on an error, which the loop reads as no folders either way.
        // @pest-mutate-ignore:RemoveArrayCast
        foreach ((array) $dirs as $dir) {
            self::rmdir($dir);
        }
    }

    /**
     * Delete job folders older than the archive lifetime.
     *
     * Runs on a daily event. Archives are a safety net for a decision made in
     * one sitting, not long-term storage, and a library's worth of zips sitting
     * in uploads is its own disk problem.
     */
    public static function cleanup(): void
    {
        $base = self::base_dir();

        if (! is_dir($base)) {
            return;
        }

        $cutoff = time() - self::TTL;

        /** @var list<string> $dirs */
        $dirs = glob($base.'/*', GLOB_ONLYDIR);

        foreach ((array) $dirs as $dir) {
            if (filemtime($dir) < $cutoff) {
                self::rmdir($dir);
            }
        }
    }
}
