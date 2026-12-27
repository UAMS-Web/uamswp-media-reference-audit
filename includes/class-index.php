<?php

/**
 * Attachment lookup index and URL resolution.
 */
defined('ABSPATH') || exit;

/**
 * Builds and queries the filename index.
 */
class UAMS_MRA_Index
{
    /**
     * Normalize a file path so that every generated size collapses onto the original.
     *
     * Strips query strings, size suffixes (-1024x768), -scaled, -rotated, and the
     * -e1234567890 suffix WordPress adds to edited images, in whatever order they
     * are stacked. Backslashes are read as separators on every platform.
     *
     * @param  scalar|null  $file  Relative or absolute path or URL fragment; any other value is cast to a string.
     * @param  bool  $is_file_name  Whether the value names a stored file, where `?` and `#` are part of the name.
     *                              A full URL is still read as a URL.
     * @return array{string, string} {path_norm, base_norm}
     */
    public static function normalize($file, bool $is_file_name = false): array
    {
        $file = (string) $file;
        // In a URL, `?` and `#` start a query string and a fragment. Some sites store a full URL as the file.
        if (! $is_file_name || str_contains($file, '://')) {
            // preg_replace() returns null only on a regex engine failure, and rawurldecode() reads null as the empty string, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveStringCast
            $file = (string) preg_replace('#[?\#].*$#', '', $file);
        }

        // A decoded Latin-1 escape such as `%E9` is not UTF-8, and `$wpdb` refuses a whole query that carries it.
        // PHP 8.3's `mb_substr()` replaces such a byte and 8.2's keeps it, so it is replaced here for both. Not with
        // the default `?`: a second pass over the result would cut the name there as a query string.
        $substitute = mb_substitute_character();
        mb_substitute_character(0x5F);
        $file = mb_scrub(rawurldecode($file), 'UTF-8');
        mb_substitute_character($substitute);
        // A `?` or `#` that was written as an escape is part of the name. A base name is normalized again when it is
        // looked up, so left in place the second pass would cut the name there. The stand-in is `*`, which WordPress
        // strips from an uploaded name, so it cannot make the name match a different file.
        $file = str_replace(['?', '#'], '*', $file);

        // One separator, whatever the source wrote: dirname() and basename() read a
        // backslash as one only on Windows, so left alone the same value would split
        // differently there. This also covers the slash-escaped `\/` of block JSON
        // and a `%5C` that decoding just produced.
        $file = str_replace('\\', '/', $file);
        $file = strtolower(trim($file, "/ \t\n\r\0\x0B"));

        // Equivalent: a leading `/` only adds an empty first segment, which the segment filter drops below.
        // @pest-mutate-ignore:UnwrapLtrim
        $dir = ltrim(dirname($file), '/');
        $base = basename($file);
        // Equivalent: `$file` was lower-cased above, so its extension already is.
        // @pest-mutate-ignore:UnwrapStrtolower
        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        $name = pathinfo($base, PATHINFO_FILENAME);

        // Repeat until nothing more comes off: WordPress stacks suffixes in either
        // order (an edit stamp after -scaled, a size after an edit stamp), and one
        // pass in a fixed order leaves whatever the last pattern uncovered.
        $patterns = self::derivative_patterns();

        do {
            $before = $name;

            foreach ($patterns as $pattern) {
                // Equivalent: preg_replace() returns null only when a filtered pattern
                // fails to run, and null reaches the next call as an empty string either
                // way. The cast is for the analyzer, which sees string|null.
                // @pest-mutate-ignore:RemoveStringCast
                $name = (string) preg_replace($pattern, '', $name);
            }
        } while ($name !== $before);

        $base_norm = $ext !== '' ? $name.'.'.$ext : $name;

        // Keep only the trailing YYYY/MM (or custom folder) segments so that
        // year/month folders match whether or not the URL carried a full path.
        // Equivalent: array_slice() renumbers a list, so the keys array_filter() leaves gaps in never reach the output.
        // @pest-mutate-ignore:UnwrapArrayValues
        $parts = array_values(
            array_filter(
                explode('/', $dir),
                static fn ($segment): bool => ! in_array($segment, ['', '.', '..'], true)
            )
        );
        $tail = array_slice($parts, -2);
        $path_norm = ($tail !== [] ? implode('/', $tail).'/' : '').$base_norm;

        return [
            mb_substr($path_norm, 0, 255),
            mb_substr($base_norm, 0, 191),
        ];
    }

    /**
     * Suffixes WordPress and themes append when they generate a derivative.
     *
     * Applied in order, so a size suffix comes off before -scaled underneath it.
     *
     * The size pattern allows a short trailing crop marker -- hero-768x432-cc.jpg
     * -- because themes that build their own derivatives put one there. Without
     * it that URL resolves to a filename no attachment has, and a file the page
     * is visibly displaying reports as unreferenced, which is the one direction
     * this plugin must never be wrong in.
     *
     * The marker is letters only and at most four of them, so a real filename
     * ending in something like -1920x1080-v2 keeps its name. Over-matching here
     * marks an extra file as referenced, which is safe; under-matching deletes a
     * live one.
     *
     * @return array<string> Regexes applied to the filename, extension already removed.
     */
    public static function derivative_patterns(): array
    {
        /** @var array<string> $patterns */
        $patterns = (array) apply_filters(
            'uams_mra_derivative_patterns',
            [
                '#-\d{1,5}x\d{1,5}(?:-[a-z]{1,4})?$#i',
                '#-scaled$#i',
                '#-rotated$#i',
                '#-e\d{10,}$#i',
            ]
        );

        return $patterns;
    }

    /**
     * Index one batch of attachments.
     *
     * @param  int  $after  Last attachment ID processed.
     * @param  int  $limit  Batch size.
     * @return array{int, int} {count, last_id}
     *
     * @throws UAMS_MRA_Scan_Read_Exception When the attachments cannot be read.
     * @throws UAMS_MRA_Scan_Write_Exception When the index cannot be written.
     */
    public static function build_batch($after, $limit): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */

        /** @var list<object{ID: string, file: string|null}> $rows */
        $rows = self::checked_read($wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, pm.meta_value AS file
				 FROM %i p
				 LEFT JOIN %i pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attached_file'
				 WHERE p.post_type = 'attachment' AND p.ID > %d
				 ORDER BY p.ID ASC
				 LIMIT %d",
                $wpdb->posts,
                $wpdb->postmeta,
                $after,
                $limit
            )
        ), 'the attachments to build %s');

        if (empty($rows)) {
            return [0, $after];
        }

        /** @var list<literal-string> $values */
        $values = [];
        $args = [];
        $last_id = $after;

        foreach ($rows as $row) {
            $last_id = (int) $row->ID;
            $file = $row->file;
            if (! $file) {
                // `get_post_meta()` reads a numeric string as the same ID, so the cast changes nothing.
                // @pest-mutate-ignore:RemoveIntegerCast
                /** @var scalar|null $stored_file */
                $stored_file = get_post_meta((int) $row->ID, '_wp_attached_file', true);
                $file = $stored_file;
            }

            [$path_norm, $base_norm] = self::normalize($file, true);

            $values[] = '(%d,%s,%s)';
            $args[] = (int) $row->ID;
            $args[] = $path_norm;
            $args[] = $base_norm;
        }

        $sql = 'REPLACE INTO %i (attachment_id, path_norm, base_norm) VALUES '.implode(',', $values);
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the query holds the fixed `%d`/`%s` tuples, and the table name and every value are bound through `prepare()`.
        /** @var string $statement */
        $statement = $wpdb->prepare($sql, UAMS_MRA_Store::index_table(), ...$args);
        $written = $wpdb->query($statement);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        // An attachment with no index row cannot be matched by path, so it would look unreferenced.
        if ($written === false) {
            $table = UAMS_MRA_Store::index_table();

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is never printed as it stands: the screen passes it through `esc_html()`, and WP-CLI prints plain text.
            throw new UAMS_MRA_Scan_Write_Exception($table, sprintf('Could not write %s: %s', $table, $wpdb->last_error !== '' ? $wpdb->last_error : 'the query was empty'));
        }

        return [count($rows), $last_id];
    }

    /**
     * Resolve a batch of candidate file paths to attachment IDs.
     *
     * Exact path match wins. When only the basename matches and several
     * attachments share it, every candidate is returned, because marking an
     * extra file as referenced is far safer than missing a live one.
     *
     * @param  array  $candidates  Raw path or URL fragments.
     * @param  array<int, string>  $candidates
     * @return list<int> Attachment IDs.
     *
     * @throws UAMS_MRA_Scan_Read_Exception When the index cannot be read.
     */
    public static function resolve_paths(array $candidates): array
    {
        $ids = [];

        foreach (self::resolve_map($candidates) as $matched) {
            foreach ($matched as $id) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Resolve candidates and keep track of which one matched what.
     *
     * Same matching as resolve_paths(), but the caller gets to see which
     * candidate produced which attachments. The render step needs that to say
     * *where* a file it recognized was being served from.
     *
     * @param  array  $candidates  Raw path or URL fragments.
     * @param  array<int, string>  $candidates
     * @return array<string, list<int>> base_norm => array of attachment IDs.
     *
     * @throws UAMS_MRA_Scan_Read_Exception When the index cannot be read.
     */
    public static function resolve_map(array $candidates): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        if ($candidates === []) {
            return [];
        }

        $bases = [];

        foreach ($candidates as $candidate) {
            // Both readings: the URL's, and the whole text as a file name, for a link that writes a name's `#` or `?`
            // without escaping it. An extra match only marks one more file as used.
            foreach ([false, true] as $is_file_name) {
                [, $base_norm] = self::normalize($candidate, $is_file_name);

                if ($base_norm !== '') {
                    $bases[$base_norm] = $base_norm;
                }
            }
        }

        if ($bases === []) {
            return [];
        }

        /** @var array<string, list<int>> $out */
        $out = [];

        // Chunk to keep the IN() lists inside packet limits.
        foreach (array_chunk($bases, 400) as $chunk) {
            /** @var literal-string $placeholders */
            $placeholders = rtrim(str_repeat('%s,', count($chunk)), ',');
            $sql = "SELECT attachment_id, base_norm FROM %i WHERE base_norm IN ({$placeholders})";
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the query holds one `%s` per bound base name, and the table name and every name are bound through `prepare()`.
            /** @var list<object{attachment_id: string, base_norm: string}> $found_rows */
            $found_rows = self::checked_read($wpdb->get_results($wpdb->prepare($sql, UAMS_MRA_Store::index_table(), ...$chunk)), '%s');
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
            foreach ($found_rows as $row) {
                $out[$row->base_norm][] = (int) $row->attachment_id;
            }
        }

        return $out;
    }

    /**
     * Filter a list of integers down to those that are real attachment IDs.
     *
     * @param  array  $ids  Candidate IDs.
     * @param  array<int, float|int|string>  $ids
     * @return list<int>
     *
     * @throws UAMS_MRA_Scan_Read_Exception When the index cannot be read.
     */
    public static function filter_attachment_ids(array $ids): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $ids = array_unique(array_filter(array_map(intval(...), $ids)));
        if ($ids === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            /** @var literal-string $placeholders */
            $placeholders = rtrim(str_repeat('%d,', count($chunk)), ',');
            $sql = "SELECT attachment_id FROM %i WHERE attachment_id IN ({$placeholders})";
            // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the query holds one `%d` per bound ID, and the table name and every ID are bound through `prepare()`.
            /** @var list<string> $found */
            $found = self::checked_read($wpdb->get_col($wpdb->prepare($sql, UAMS_MRA_Store::index_table(), ...$chunk)), '%s');
            // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
            foreach ($found as $id) {
                $out[] = (int) $id;
            }
        }

        return $out;
    }

    /**
     * Pass a successful read through, or throw on a failed one.
     *
     * A failed query returns an empty list, the same as one that matched nothing, and here that would leave a
     * referenced file looking unreferenced. So the database error is read as well.
     *
     * @param  mixed  $rows  What `get_results()` or `get_col()` returned.
     * @param  string  $what  What was being read, with `%s` where the index table is named.
     * @return array<mixed>
     *
     * @throws UAMS_MRA_Scan_Read_Exception When the read failed.
     */
    private static function checked_read(mixed $rows, string $what): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        if (! is_array($rows) || $wpdb->last_error !== '') {
            $table = UAMS_MRA_Store::index_table();

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the message is never printed as it stands: the screen passes it through `esc_html()`, and WP-CLI prints plain text.
            throw new UAMS_MRA_Scan_Read_Exception($table, sprintf('Could not read %s: %s', sprintf($what, $table), $wpdb->last_error !== '' ? $wpdb->last_error : 'the query was empty'));
        }

        return $rows;
    }
}
