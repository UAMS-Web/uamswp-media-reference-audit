<?php
/**
 * Admin screen and request handling.
 */
defined('ABSPATH') || exit;

/**
 * Wires up the Media Audit screen.
 *
 * @phpstan-import-type ArchiveJob from UAMS_MRA_Archive
 * @phpstan-import-type RepointJob from UAMS_MRA_Repoint
 */
class UAMS_MRA_Admin
{
    const SLUG = 'uams-media-audit';

    /**
     * Offsite media report slug.
     */
    const SLUG_OFFSITE = 'uams-media-audit-offsite';

    /**
     * Bytes read and sent at a time when an archive part is downloaded.
     */
    private const DOWNLOAD_CHUNK_BYTES = MB_IN_BYTES;

    /**
     * Hook everything up.
     */
    public function __construct()
    {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('admin_init', [$this, 'handle_requests']);
        add_action('admin_post_uams_mra_export', [$this, 'export_csv']);
        add_action('admin_post_uams_mra_offsite_export', [$this, 'export_offsite_csv']);
        add_action('wp_ajax_uams_mra_scan_start', [$this, 'ajax_start']);
        add_action('wp_ajax_uams_mra_scan_step', [$this, 'ajax_step']);
        add_action('wp_ajax_uams_mra_triage', [$this, 'ajax_triage']);
        add_action('wp_ajax_uams_mra_archive_start', [$this, 'ajax_archive_start']);
        add_action('wp_ajax_uams_mra_archive_step', [$this, 'ajax_archive_step']);
        add_action('admin_post_uams_mra_archive_download', [$this, 'download_archive']);
        add_action('wp_ajax_uams_mra_repoint_plan', [$this, 'ajax_repoint_plan']);
        add_action('wp_ajax_uams_mra_repoint_apply', [$this, 'ajax_repoint_apply']);
        add_action('wp_ajax_uams_mra_repoint_step', [$this, 'ajax_repoint_step']);
        add_action('wp_ajax_uams_mra_repoint_sideload', [$this, 'ajax_repoint_sideload']);
    }

    /**
     * Register the submenu.
     */
    public function add_menu(): void
    {
        add_submenu_page(
            'upload.php',
            __('Media Audit', 'uams-mra'),
            __('Media Audit', 'uams-mra'),
            UAMS_MRA_CAP,
            self::SLUG,
            [$this, 'render']
        );

        add_submenu_page(
            'upload.php',
            __('Offsite Media', 'uams-mra'),
            __('Offsite Media', 'uams-mra'),
            UAMS_MRA_CAP,
            self::SLUG_OFFSITE,
            [$this, 'render_offsite']
        );
    }

    /**
     * Is the current screen ours.
     *
     * @param  string  $hook  Hook suffix.
     */
    protected function is_screen($hook): bool
    {
        return in_array(
            $hook,
            ['media_page_'.self::SLUG, 'media_page_'.self::SLUG_OFFSITE],
            true
        );
    }

    /**
     * Load assets.
     *
     * @param  string  $hook  Hook suffix.
     */
    public function enqueue($hook): void
    {
        if (! $this->is_screen($hook)) {
            return;
        }

        /** @var string $version */
        $version = UAMS_MRA_VERSION;

        wp_enqueue_style('uams-mra-admin', UAMS_MRA_URL.'assets/css/admin.css', [], $version);
        wp_enqueue_script('uams-mra-admin', UAMS_MRA_URL.'assets/js/admin.js', [], $version, true);

        wp_localize_script(
            'uams-mra-admin',
            'UAMSMRA',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('uams_mra_scan'),
                'triageNonce' => wp_create_nonce('uams_mra_triage'),
                'archiveNonce' => wp_create_nonce('uams_mra_archive'),
                'repointNonce' => wp_create_nonce('uams_mra_repoint'),
                'i18n' => [
                    'confirmDelete' => __('This permanently deletes the selected files and every generated size. It cannot be undone. Continue?', 'uams-mra'),
                    'confirmScan' => __('Start a new scan? This replaces the previous results.', 'uams-mra'),
                    'failed' => __('The scan stopped with an error. Reload the page and try again.', 'uams-mra'),
                    'noSelection' => __('Select at least one file first.', 'uams-mra'),
                    'saved' => __('Saved', 'uams-mra'),
                    'saveFailed' => __('Not saved', 'uams-mra'),
                    'confirmMarked' => __('Permanently delete every file marked Delete? This cannot be undone.', 'uams-mra'),
                    'archiving' => __('Building the archive…', 'uams-mra'),
                    'archiveFailed' => __('The archive stopped with an error. Reload and try again.', 'uams-mra'),
                    'archiveDone' => __('Archive ready.', 'uams-mra'),
                    'confirmRepoint' => __('Rewrite these stored URLs to point at this library? Pages are updated through the editor, so each change is kept as a revision. Take a database backup first.', 'uams-mra'),
                    'repointFailed' => __('The job stopped with an error. Reload and try again.', 'uams-mra'),
                    'repointResuming' => __('A file took the request down. Skipping it and carrying on (resume %d)…', 'uams-mra'),
                    'repointFatal' => __('The server did not answer. This is usually PHP running out of time or memory on a download -- lower "Files downloaded per batch" in Scan settings, then click again to carry on. The PHP error log will have the detail.', 'uams-mra'),
                    'confirmSideload' => __('Download these files from the other host into this media library? Nothing is rewritten yet -- you repoint them afterwards.', 'uams-mra'),
                ],
            ]
        );
    }

    /**
     * Handle settings saves and bulk deletes.
     */
    public function handle_requests(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (! isset($_GET['page']) || $_GET['page'] !== self::SLUG) {
            return;
        }

        if (! current_user_can(UAMS_MRA_CAP)) {
            return;
        }

        $this->maybe_save_settings();
        $this->maybe_delete();
        $this->maybe_delete_marked();
        $this->maybe_build_selection();
        $this->maybe_delete_selection();
        $this->maybe_discard_archive();
    }

    /**
     * Save the settings form.
     */
    protected function maybe_save_settings(): void
    {
        if (! isset($_POST['uams_mra_save_settings'])) {
            return;
        }

        check_admin_referer('uams_mra_settings');

        $defaults = uams_mra_default_settings();
        $settings = [];

        foreach (['include_revisions', 'include_numeric_meta', 'include_usermeta', 'include_termmeta', 'include_comments', 'include_network', 'include_render', 'include_offsite'] as $key) {
            $settings[$key] = isset($_POST[$key]) ? 1 : 0;
        }

        // A posted settings form holds its text and numbers as text.
        /** @var array<string, string> $_POST */
        $settings['extra_paths'] = isset($_POST['extra_paths'])
            ? sanitize_textarea_field(wp_unslash($_POST['extra_paths']))
            : '';

        foreach (['batch_posts', 'batch_meta', 'batch_index', 'batch_finalize'] as $key) {
            $value = isset($_POST[$key]) ? absint($_POST[$key]) : $defaults[$key];
            $settings[$key] = max(10, min(10000, $value));
        }

        // Render batches are HTTP requests rather than rows, so they get their
        // own much smaller range instead of the shared 10-10000 clamp.
        $value = isset($_POST['batch_render']) ? absint($_POST['batch_render']) : $defaults['batch_render'];
        $settings['batch_render'] = max(1, min(25, $value));

        $value = isset($_POST['render_max_pages']) ? absint($_POST['render_max_pages']) : $defaults['render_max_pages'];
        $settings['render_max_pages'] = max(1, min(5000, $value));

        $value = isset($_POST['batch_repoint']) ? absint($_POST['batch_repoint']) : $defaults['batch_repoint'];
        $settings['batch_repoint'] = max(1, min(25, $value));

        $value = isset($_POST['batch_sideload']) ? absint($_POST['batch_sideload']) : $defaults['batch_sideload'];
        $settings['batch_sideload'] = max(1, min(10, $value));

        $value = isset($_POST['sideload_max_mb']) ? absint($_POST['sideload_max_mb']) : $defaults['sideload_max_mb'];
        $settings['sideload_max_mb'] = max(1, min(2048, $value));

        update_option('uams_mra_settings', $settings);

        add_settings_error('uams-mra', 'uams_mra_saved', __('Settings saved.', 'uams-mra'), 'success');
    }

    /**
     * Run a bulk delete.
     */
    protected function maybe_delete(): void
    {
        // The bulk action names are text, and the selected IDs are a list of text.
        /** @var array{action?: string, action2?: string, ids?: array<array-key, string>} $_POST */
        // Any text other than the action name takes the same branch as an empty one, so the default changes nothing.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        $action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        if ($action !== 'uams_mra_delete') {
            // Any text other than the action name takes the same branch as an empty one, so the default changes nothing.
            // @pest-mutate-ignore:EmptyStringToNotEmpty
            $action = isset($_POST['action2']) ? sanitize_key(wp_unslash($_POST['action2'])) : '';
        }

        if ($action !== 'uams_mra_delete') {
            return;
        }

        check_admin_referer('bulk-media_items');

        // The selected IDs are a list of text.
        /** @var array{ids?: array<array-key, string>, uams_mra_force?: string} $_POST */
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every element is cast to a non-negative integer by `absint()`.
        $ids = isset($_POST['ids']) ? array_map(absint(...), (array) wp_unslash($_POST['ids'])) : [];
        $ids = array_filter($ids);

        if ($ids === []) {
            add_settings_error('uams-mra', 'uams_mra_none', __('No files were selected, so nothing was deleted.', 'uams-mra'), 'warning');

            return;
        }

        $this->report_delete($this->delete_ids($ids, ! empty($_POST['uams_mra_force'])));
    }

    /**
     * Delete every file currently marked Delete.
     *
     * Deliberately a button of its own rather than an entry in the bulk-actions
     * menu: it acts on the marks, not on the ticked checkboxes, and a menu entry
     * that quietly ignores the selection would be a trap.
     */
    protected function maybe_delete_marked(): void
    {
        if (! isset($_POST['uams_mra_delete_marked'])) {
            return;
        }

        check_admin_referer('bulk-media_items');

        $ids = UAMS_MRA_Triage::ids_marked('delete');

        if ($ids === []) {
            add_settings_error('uams-mra', 'uams_mra_none', __('Nothing is marked Delete, so nothing was deleted.', 'uams-mra'), 'warning');

            return;
        }

        $this->report_delete($this->delete_ids($ids, ! empty($_POST['uams_mra_force'])));
    }

    /**
     * How many of the marked files the delete button keeps, for the note beside it.
     *
     * @return string Empty when no marked file has references.
     */
    protected static function marked_kept_note(): string
    {
        $kept = UAMS_MRA_Triage::counts('ref_count > 0')['disp']['delete'];

        if ($kept === 0) {
            return '';
        }

        /* translators: %s: number of files. */
        return sprintf(__('Marked files that still have references: %s. They are kept unless the box above is ticked.', 'uams-mra'), number_format_i18n($kept));
    }

    /**
     * Permanently delete attachments, honouring the reference guard.
     *
     * A file with no scan result is guarded like a referenced one. Nothing is
     * deleted while a scan is unfinished, override or not, and a run stops when
     * a scan starts partway through it.
     *
     * @param  array  $ids  Attachment IDs.
     * @param  bool  $force  Delete even when references were recorded.
     * @param  array<array-key, int|string>  $ids
     * @return array{deleted: int, skipped: int, no_result: int, bytes: int, scanning: bool}
     */
    protected function delete_ids(array $ids, $force): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $table = UAMS_MRA_Store::results_table();
        $deleted = 0;
        $skipped = 0;
        $no_result = 0;
        $bytes = 0;
        $scanning = false;

        foreach ($ids as $id) {
            if (UAMS_MRA_Scanner::is_unfinished()) {
                $scanning = true;

                break;
            }

            // Core reads the ID as a number whatever it arrives as, and every caller passes integers, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $id = (int) $id;

            if (get_post_type($id) !== 'attachment') {
                continue;
            }

            /** @var array{ref_count: string, bytes: string}|null $row */
            $row = $wpdb->get_row($wpdb->prepare('SELECT ref_count, bytes FROM %i WHERE attachment_id = %d', $table, $id), ARRAY_A);

            if (! $row && ! $force) {
                $no_result++;

                continue;
            }

            // The count is compared with 0, which converts the stored text to a number anyway, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            if ($row && (int) $row['ref_count'] > 0 && ! $force) {
                $skipped++;

                continue;
            }

            // A file with no result is measured before it goes, the way a scan would have.
            $size = $row ? 0 : UAMS_MRA_Scanner::attachment_bytes($id);

            if (wp_delete_attachment($id, true)) {
                $deleted++;
                // Adding stored text to a number converts it the same way, so the cast changes nothing.
                // @pest-mutate-ignore:RemoveIntegerCast
                $bytes += $row ? (int) $row['bytes'] : $size;
                // The ID is an integer, which the default format writes as the same digits, so the explicit format changes nothing.
                // @pest-mutate-ignore:RemoveArrayItem
                $format = ['%d'];
                $wpdb->delete($table, ['attachment_id' => $id], $format);
            }
        }

        return [
            'deleted' => $deleted,
            'skipped' => $skipped,
            'no_result' => $no_result,
            'bytes' => $bytes,
            'scanning' => $scanning,
        ];
    }

    /**
     * The message for a delete refused, or stopped, because a scan has not finished.
     *
     * @param  int  $deleted  How many went before the scan started.
     */
    private static function scanning_message(int $deleted = 0): string
    {
        if ($deleted > 0) {
            /* translators: %s: number of files. */
            return sprintf(__('A scan started while deleting, so the run stopped. Files deleted before that: %s.', 'uams-mra'), number_format_i18n($deleted));
        }

        return __('A scan has not finished, so nothing was deleted. Run a scan to the end, then delete.', 'uams-mra');
    }

    /**
     * The sentence about files kept for want of a scan result.
     *
     * @param  int  $count  How many were kept.
     * @return string Empty when none were.
     */
    private static function no_result_sentence(int $count): string
    {
        if ($count === 0) {
            return '';
        }

        /* translators: %s: number of files. */
        return ' '.sprintf(__('Files kept because they have no scan result: %s. Scan again, or tick the override box to delete them.', 'uams-mra'), number_format_i18n($count));
    }

    /**
     * Turn a delete run into an admin notice.
     *
     * @param  array  $result  From delete_ids().
     * @param  array{deleted: int, skipped: int, no_result: int, bytes: int, scanning: bool}  $result
     */
    protected function report_delete(array $result): void
    {
        if ($result['scanning']) {
            add_settings_error('uams-mra', 'uams_mra_scanning', self::scanning_message($result['deleted']), 'warning');

            return;
        }

        $message = sprintf(
            /* translators: 1: number of files, 2: disk space freed. */
            __('Deleted %1$s files and freed %2$s.', 'uams-mra'),
            number_format_i18n($result['deleted']),
            size_format($result['bytes'], 1)
        );

        if ($result['skipped']) {
            $message .= ' '.sprintf(
                /* translators: %s: number of files. */
                __('Kept %s files that still have references. Tick the override box to delete those.', 'uams-mra'),
                number_format_i18n($result['skipped'])
            );
        }

        $message .= self::no_result_sentence($result['no_result']);

        add_settings_error('uams-mra', 'uams_mra_deleted', $message, $result['skipped'] || $result['no_result'] ? 'warning' : 'success');
    }

    /* ---------------------------------------------------------------------
     * AJAX
     * ------------------------------------------------------------------ */

    /* ---------------------------------------------------------------------
     * Selection and archive
     * ------------------------------------------------------------------ */

    /**
     * URL of one of this plugin's screens.
     *
     * @param  array  $args  Query args.
     * @param  array<string, int|string>  $args
     * @return string
     */
    public static function url(array $args = [])
    {
        return add_query_arg($args, menu_page_url(self::SLUG, false));
    }

    /**
     * Park a message for the next page load.
     *
     * add_settings_error() does not survive the redirect that follows a delete,
     * and rendering the result inline would leave a resubmit on refresh.
     *
     * @param  string  $message  Message.
     * @param  string  $type  success, warning, or error.
     */
    protected function notice($message, $type = 'success'): void
    {
        update_user_meta(
            get_current_user_id(),
            '_uams_mra_notice',
            [
                'message' => $message,
                'type' => $type,
            ]
        );
    }

    /**
     * Show and forget any parked message.
     */
    protected function flash_notice(): void
    {
        $notice = get_user_meta(get_current_user_id(), '_uams_mra_notice', true);

        if (! is_array($notice) || empty($notice['message'])) {
            return;
        }

        delete_user_meta(get_current_user_id(), '_uams_mra_notice');

        // The notice was stored by `notice()` with a message and a type.
        /** @var array{message: string, type: string} $notice */
        add_settings_error('uams-mra', 'uams_mra_flash', $notice['message'], $notice['type']);
    }

    /**
     * Build a working set from the filter on screen or from pasted text.
     */
    protected function maybe_build_selection(): void
    {
        $from_filter = isset($_POST['uams_mra_select_filter']);
        $from_text = isset($_POST['uams_mra_select_text']);

        if (! $from_filter && ! $from_text) {
            return;
        }

        check_admin_referer('uams_mra_select');

        if ($from_filter) {
            /** @var array<int, int> $ids */
            $ids = UAMS_MRA_Selection::ids_matching_filter();

            if ($ids === []) {
                $this->notice(__('That filter matches no files.', 'uams-mra'), 'warning');
                wp_safe_redirect(wp_get_referer() ?: self::url());
                exit;
            }

            UAMS_MRA_Selection::store($ids);

            if (count($ids) > UAMS_MRA_Selection::MAX) {
                /* translators: %s: most files one selection holds. */
                $this->notice(sprintf(__('That filter matches more files than one selection holds, so only the %s largest are listed here. Archive and delete these, then select again for the rest.', 'uams-mra'), number_format_i18n(UAMS_MRA_Selection::MAX)), 'warning');
            }

            wp_safe_redirect(self::url(['action' => 'review']));
            exit;
        }

        // The pasted list is text.
        /** @var array{uams_mra_select_filter?: string, uams_mra_select_text?: string, pasted?: string} $_POST */
        // Pasted text that matches nothing and no text at all end in the same notice and redirect, so the default changes nothing.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        $text = isset($_POST['pasted']) ? sanitize_textarea_field(wp_unslash($_POST['pasted'])) : '';
        $resolved = UAMS_MRA_Selection::resolve_text($text);

        if (empty($resolved['ids'])) {
            $this->notice(__('None of that matched a file in the last scan. Paste attachment IDs, filenames, or URLs.', 'uams-mra'), 'warning');
            wp_safe_redirect(wp_get_referer() ?: self::url());
            exit;
        }

        UAMS_MRA_Selection::store($resolved['ids']);
        $left_out = [];

        if (count($resolved['ids']) > UAMS_MRA_Selection::MAX) {
            $left_out[] = sprintf(
                /* translators: 1: most files one selection holds, 2: number matched. */
                __('One selection holds %1$s files, so only the first %1$s of the %2$s matched are listed here.', 'uams-mra'),
                number_format_i18n(UAMS_MRA_Selection::MAX),
                number_format_i18n(count($resolved['ids']))
            );
        }

        if (! empty($resolved['unmatched'])) {
            $left_out[] = sprintf(
                /* translators: 1: number matched, 2: number not matched, 3: the unmatched entries. */
                __('Matched %1$s files. %2$s entries matched nothing and were left out: %3$s', 'uams-mra'),
                number_format_i18n(count($resolved['ids'])),
                number_format_i18n(count($resolved['unmatched'])),
                implode(', ', array_slice($resolved['unmatched'], 0, 20))
            );
        }

        if ($left_out !== []) {
            $this->notice(implode(' ', $left_out), 'warning');
        }

        wp_safe_redirect(self::url(['action' => 'review']));
        exit;
    }

    /**
     * Delete the working set.
     */
    protected function maybe_delete_selection(): void
    {
        if (! isset($_POST['uams_mra_delete_selection'])) {
            return;
        }

        check_admin_referer('uams_mra_review');

        $ids = UAMS_MRA_Selection::get();

        if ($ids === []) {
            $this->notice(__('Nothing is selected, so nothing was deleted.', 'uams-mra'), 'warning');
            wp_safe_redirect(self::url());
            exit;
        }

        $result = $this->delete_ids($ids, ! empty($_POST['uams_mra_force']));

        // The selection stays, so the same files can be deleted once the scan has finished.
        if ($result['scanning']) {
            $this->notice(self::scanning_message($result['deleted']), 'warning');
            wp_safe_redirect(self::url(['action' => 'review']));
            exit;
        }

        $message = sprintf(
            /* translators: 1: number of files, 2: disk space freed. */
            __('Deleted %1$s files and freed %2$s.', 'uams-mra'),
            number_format_i18n($result['deleted']),
            size_format($result['bytes'], 1)
        );

        if ($result['skipped']) {
            $message .= ' '.sprintf(
                /* translators: %s: number of files. */
                __('Kept %s that still have references. Tick the override box to delete those too.', 'uams-mra'),
                number_format_i18n($result['skipped'])
            );
        }

        $message .= self::no_result_sentence($result['no_result']);

        $this->notice($message, $result['skipped'] || $result['no_result'] ? 'warning' : 'success');

        UAMS_MRA_Selection::clear();

        wp_safe_redirect(self::url());
        exit;
    }

    /**
     * Throw away the built archive.
     */
    protected function maybe_discard_archive(): void
    {
        if (! isset($_POST['uams_mra_discard_archive'])) {
            return;
        }

        check_admin_referer('uams_mra_review');

        UAMS_MRA_Archive::discard();

        $this->notice(__('Archive discarded.', 'uams-mra'));

        wp_safe_redirect(self::url(['action' => 'review']));
        exit;
    }

    /**
     * Begin building the archive.
     */
    public function ajax_archive_start(): void
    {
        check_ajax_referer('uams_mra_archive', 'nonce');

        if (! current_user_can(UAMS_MRA_CAP)) {
            $this->send_json_error(['message' => __('You do not have permission to do this.', 'uams-mra')], 403);
        }

        $job = UAMS_MRA_Archive::start(UAMS_MRA_Selection::get());

        if (is_wp_error($job)) {
            $this->send_json_error(['message' => $job->get_error_message()], 400);
        }

        // send_json_error() ends the request, so only a job reaches this line.
        /** @var ArchiveJob $job */
        wp_send_json_success($this->archive_payload($job));
    }

    /**
     * Add the next batch to the archive.
     */
    public function ajax_archive_step(): void
    {
        check_ajax_referer('uams_mra_archive', 'nonce');

        if (! current_user_can(UAMS_MRA_CAP)) {
            $this->send_json_error(['message' => __('You do not have permission to do this.', 'uams-mra')], 403);
        }

        $job = UAMS_MRA_Archive::step();

        if (is_wp_error($job)) {
            $this->send_json_error(['message' => $job->get_error_message()], 400);
        }

        // send_json_error() ends the request, so only a job reaches this line.
        /** @var ArchiveJob $job */
        wp_send_json_success($this->archive_payload($job));
    }

    /**
     * Shape a job for the browser.
     *
     * @param  array  $job  Job.
     * @param  ArchiveJob  $job
     * @return array<string, mixed>
     */
    protected function archive_payload(array $job): array
    {
        $total = max(1, count($job['ids']));
        $parts = [];

        foreach ((array) $job['parts'] as $part) {
            if (empty($part['files'])) {
                continue;
            }

            $number = (int) $part['part'];
            // size_format() converts a numeric string the same way, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $size = size_format((int) $part['bytes'], 1);

            $parts[] = [
                'part' => $number,
                'name' => $part['name'],
                'size' => $size,
                'files' => (int) $part['files'],
                'url' => wp_nonce_url(
                    admin_url('admin-post.php?action=uams_mra_archive_download&part='.$number),
                    'uams_mra_archive_download'
                ),
            ];
        }

        // size_format() converts a numeric string the same way, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $bytes = size_format((int) $job['bytes'], 1);
        $skipped = count((array) $job['skipped']);
        $progress = sprintf(
            /* translators: 1: files archived, 2: total files, 3: disk space. */
            __('%1$s of %2$s files · %3$s', 'uams-mra'),
            number_format_i18n($job['files']),
            number_format_i18n(count($job['ids'])),
            $bytes
        );

        if ($skipped > 0) {
            /* translators: %s: number of files. */
            $progress .= ' · '.sprintf(__('%s left out because they could not be read', 'uams-mra'), number_format_i18n($skipped));
        }

        return [
            'done' => ! empty($job['done']),
            'percent' => min(100, (int) round(($job['cursor'] / $total) * 100)),
            'files' => (int) $job['files'],
            'bytes' => $bytes,
            'skipped' => $skipped,
            'parts' => $parts,
            'total' => count($job['ids']),
            'progress' => $progress,
        ];
    }

    /**
     * Stream one archive part to the browser.
     */
    public function download_archive(): void
    {
        if (! current_user_can(UAMS_MRA_CAP)) {
            wp_die(esc_html__('You do not have permission to download this.', 'uams-mra'));
        }

        check_admin_referer('uams_mra_archive_download');

        $job = UAMS_MRA_Archive::get_job();
        // The part number is text.
        /** @var array{part?: string} $_GET */
        // A default below the first part number finds no part, exactly like 0, so lowering it changes nothing.
        // @pest-mutate-ignore:DecrementInteger
        $part = isset($_GET['part']) ? absint(wp_unslash($_GET['part'])) : 0;

        // A missing job or a part of 0 finds no entry in the list of parts, so this one test refuses all three cases.
        if (empty($job['parts'][$part])) {
            wp_die(esc_html__('That archive is no longer available. Build it again.', 'uams-mra'));
        }

        $path = $job['dir'].'/'.$job['parts'][$part]['name'];

        // The job folder is the only place this may ever read from.
        if (! str_starts_with($path, UAMS_MRA_Archive::base_dir()) || ! file_exists($path)) {
            wp_die(esc_html__('That archive file is missing. Build it again.', 'uams-mra'));
        }

        $this->send_no_cache_headers();
        $this->send_header('Content-Type: application/zip');
        $this->send_header('Content-Disposition: attachment; filename='.basename($path));
        $this->send_header('Content-Length: '.filesize($path));

        // Chunked so a large part does not have to fit in memory.
        $handle = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions

        if ($handle) {
            while (! feof($handle)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions -- the bytes are a zip archive streamed to the browser, which escaping would corrupt.
                echo fread($handle, self::DOWNLOAD_CHUNK_BYTES);
                // PHP sends the output at exit whether or not it is flushed, so no test can see this call go missing.
                flush();
            }
            // PHP closes the file at exit, so no test can see this call go missing.
            // phpcs:ignore WordPress.WP.AlternativeFunctions
            fclose($handle);
        }

        exit;
    }

    /**
     * The review screen: one list, then archive and delete.
     */
    protected function render_review(): void
    {
        $ids = UAMS_MRA_Selection::get();
        $rows = UAMS_MRA_Selection::rows($ids);
        $totals = UAMS_MRA_Selection::totals($rows);

        // Selected files the results do not hold: added since the scan, or a scan is under way.
        $no_result = array_values(array_diff($ids, array_map(intval(...), array_column($rows, 'attachment_id'))));
        _prime_post_caches($no_result, false, true);
        $no_result = array_values(array_filter($no_result, static fn (int $id): bool => get_post_type($id) === 'attachment'));
        $totals['count'] += count($no_result);
        $no_result_bytes = [];

        foreach ($no_result as $id) {
            $no_result_bytes[$id] = UAMS_MRA_Scanner::attachment_bytes($id);
            $totals['bytes'] += $no_result_bytes[$id];

            if ($no_result_bytes[$id] === 0) {
                $totals['missing']++;
            }
        }
        $job = UAMS_MRA_Archive::get_job();
        $tiers = UAMS_MRA_Triage::tiers();

        if ($rows !== []) {
            /** @var array<int> $attachment_ids */
            $attachment_ids = wp_list_pluck($rows, 'attachment_id');
            update_meta_cache('post', $attachment_ids);
        }
        ?>
		<div class="wrap uams-mra-wrap">
			<h1><?php esc_html_e('Review selection', 'uams-mra'); ?></h1>

			<?php settings_errors('uams-mra'); ?>

			<p class="uams-mra-intro">
				<a href="<?php echo esc_url(self::url()); ?>">&larr; <?php esc_html_e('Back to results', 'uams-mra'); ?></a>
			</p>

			<?php if ($totals['count'] === 0) { ?>
				<p><?php esc_html_e('Nothing is selected. Go back and choose a filter or paste a list.', 'uams-mra'); ?></p>
				</div>
				<?php
                return;
			}

        /** @var string $total_size */
        $total_size = size_format($totals['bytes'], 1);
        ?>

			<div class="uams-mra-stats">
				<div class="uams-mra-stat">
					<span class="uams-mra-stat-label"><?php esc_html_e('Files selected', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($totals['count'])); ?></strong>
				</div>
				<div class="uams-mra-stat">
					<span class="uams-mra-stat-label"><?php esc_html_e('Disk space', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html($total_size); ?></strong>
				</div>
				<div class="uams-mra-stat">
					<span class="uams-mra-stat-label"><?php esc_html_e('Still referenced', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($totals['referenced'])); ?></strong>
					<span class="uams-mra-muted"><?php esc_html_e('skipped unless overridden', 'uams-mra'); ?></span>
				</div>
				<div class="uams-mra-stat">
					<span class="uams-mra-stat-label"><?php esc_html_e('Attached to a post', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($totals['attached'])); ?></strong>
				</div>
			</div>

			<?php if ($totals['missing']) { ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
                    /* translators: %s: number of files. */
                    echo esc_html(sprintf(__('%s of these have no file on disk. They will be left out of the archive but can still be deleted, which clears the orphaned database row.', 'uams-mra'), number_format_i18n($totals['missing'])));
			    ?>
					</p>
				</div>
			<?php } ?>

			<?php if ($no_result !== []) { ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
			        /* translators: %s: number of files. */
			        echo esc_html(sprintf(__('Selected files with no scan result: %s. Nothing is known about what uses them, so they are kept unless the box below is ticked.', 'uams-mra'), number_format_i18n(count($no_result))));
			    ?>
					</p>
				</div>
			<?php } ?>

			<?php if (! UAMS_MRA_Archive::available()) { ?>
				<div class="notice notice-error inline">
					<p><?php
			            // ZipArchive is present wherever the tests run, so this notice is never shown there and no test can see this call go missing.
			            esc_html_e('This server has no ZipArchive support, so the plugin cannot build an archive. Take your own backup before deleting anything here.', 'uams-mra');
			    ?></p>
				</div>
			<?php } ?>

			<div class="uams-mra-panel">
				<div class="uams-mra-panel-head">
					<div>
						<h2><?php esc_html_e('Archive', 'uams-mra'); ?></h2>
						<p class="uams-mra-muted">
							<?php
			    /** @var string $part_size */
			    $part_size = size_format(UAMS_MRA_Archive::part_max_bytes());
        printf(
            /* translators: %s: size of one part. */
            esc_html__('Original files plus a manifest listing every ID, title, and note. Split into parts of about %s so a failed download costs one part, not the whole set. Generated image sizes are left out; WordPress rebuilds those.', 'uams-mra'),
            esc_html($part_size)
        );
        ?>
						</p>
					</div>
					<?php if (UAMS_MRA_Archive::available()) { ?>
						<button type="button" class="button button-primary" id="uams-mra-archive">
							<?php echo $job ? esc_html__('Rebuild archive', 'uams-mra') : esc_html__('Build archive', 'uams-mra'); ?>
						</button>
					<?php } ?>
				</div>

				<div id="uams-mra-archive-progress" class="uams-mra-progress" hidden>
					<div class="uams-mra-bar"><span></span></div>
					<p id="uams-mra-archive-text" role="status" aria-live="polite"></p>
				</div>

				<div id="uams-mra-archive-parts" class="uams-mra-parts">
					<?php
                    if ($job && ! empty($job['parts'])) {
                        foreach ($job['parts'] as $part) {
                            if (empty($part['files'])) {
                                continue;
                            }
                            $href = wp_nonce_url(
                                // The number is joined into the address as the same digits, so the cast changes nothing.
                                // @pest-mutate-ignore:RemoveIntegerCast
                                admin_url('admin-post.php?action=uams_mra_archive_download&part='.(int) $part['part']),
                                'uams_mra_archive_download'
                            );
                            ?>
							<a class="button" href="<?php echo esc_url($href); ?>">
								<?php
                                echo esc_html(
                                    sprintf(
                                        /* translators: 1: part number, 2: file count, 3: size. */
                                        __('Download part %1$d (%2$s files, %3$s)', 'uams-mra'),
                                        // sprintf() reads the part number as a number either way, so the cast changes nothing.
                                        // @pest-mutate-ignore:RemoveIntegerCast
                                        (int) $part['part'],
                                        // number_format_i18n() converts a numeric string the same way, so the cast changes nothing.
                                        // @pest-mutate-ignore:RemoveIntegerCast
                                        number_format_i18n((int) $part['files']),
                                        // size_format() converts a numeric string the same way, so the cast changes nothing.
                                        // @pest-mutate-ignore:RemoveIntegerCast
                                        size_format((int) $part['bytes'], 1)
                                    )
                                );
                            ?>
							</a>
							<?php
                        }
                    }
        ?>
				</div>

				<?php if ($job && ! empty($job['skipped'])) { ?>
					<p class="uams-mra-left-out">
						<?php
                        /* translators: %s: number of files. */
                        echo esc_html(sprintf(__('Files left out of this archive because they could not be read: %s. The archive cannot bring them back once they are deleted.', 'uams-mra'), number_format_i18n(count($job['skipped']))));
				    ?>
					</p>
				<?php } ?>

				<?php if ($job) { ?>
					<form method="post" class="uams-mra-discard">
						<?php wp_nonce_field('uams_mra_review'); ?>
						<input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>" />
						<input type="hidden" name="action" value="review" />
						<button type="submit" name="uams_mra_discard_archive" value="1" class="button-link">
							<?php esc_html_e('Discard this archive', 'uams-mra'); ?>
						</button>
						<span class="uams-mra-muted">
							<?php esc_html_e('Archives are deleted automatically after a day.', 'uams-mra'); ?>
						</span>
					</form>
				<?php } ?>
			</div>

			<table class="wp-list-table widefat fixed striped uams-mra-review-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e('File', 'uams-mra'); ?></th>
						<th scope="col"><?php esc_html_e('Tier', 'uams-mra'); ?></th>
						<th scope="col"><?php esc_html_e('Decision', 'uams-mra'); ?></th>
						<th scope="col"><?php esc_html_e('References', 'uams-mra'); ?></th>
						<th scope="col"><?php esc_html_e('Disk space', 'uams-mra'); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
        foreach ($rows as $row) {
            /** @var array{attachment_id: numeric-string, title: string, file: string, mime: string, bytes: numeric-string, ref_count: numeric-string} $row */
            // The ID is read as a number wherever it is used, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $id = (int) $row['attachment_id'];
            // esc_html() converts a number to text itself, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveStringCast
            $id_text = (string) $id;
            // esc_url() reads null as the empty text, so the cast only avoids a deprecation notice that the suite does not fail on.
            // @pest-mutate-ignore:RemoveStringCast
            $edit_link = (string) get_edit_post_link($id);
            // The count is only compared with 0, which converts stored text to a number anyway, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $ref_count = (int) $row['ref_count'];
            $tier = UAMS_MRA_Triage::tier($row);
            $mark = UAMS_MRA_Triage::get($id);
            /** @var string $bytes_text */
            $bytes_text = $row['bytes'] ? size_format($row['bytes'], 1) : __('File missing', 'uams-mra');
            ?>
						<tr>
							<td>
								<strong><a href="<?php echo esc_url($edit_link); ?>"><?php echo esc_html($row['title'] !== '' ? $row['title'] : __('(no title)', 'uams-mra')); ?></a></strong>
								<div class="uams-mra-file"><?php echo esc_html($row['file']); ?></div>
								<div class="uams-mra-meta">ID <?php echo esc_html($id_text); ?> &middot; <?php echo esc_html($row['mime']); ?></div>
							</td>
							<td>
								<span class="uams-mra-tier uams-mra-tier-<?php echo esc_attr($tier); ?>"><?php echo esc_html($tiers[$tier]['label']); ?></span>
							</td>
							<td>
								<?php if ($mark['d']) { ?>
									<?php $labels = UAMS_MRA_Triage::dispositions(); ?>
									<strong><?php echo esc_html($labels[$mark['d']]); ?></strong>
									<?php if ($mark['n']) { ?>
										<div class="uams-mra-meta"><?php echo esc_html($mark['n']); ?></div>
									<?php } ?>
								<?php } else { ?>
									<span class="uams-mra-muted"><?php esc_html_e('Undecided', 'uams-mra'); ?></span>
								<?php } ?>
							</td>
							<td>
								<?php if ($ref_count > 0) { ?>
									<span class="uams-mra-badge uams-mra-badge-ok"><?php echo esc_html(number_format_i18n($ref_count)); ?></span>
								<?php } else { ?>
									<span class="uams-mra-muted"><?php esc_html_e('None', 'uams-mra'); ?></span>
								<?php } ?>
							</td>
							<td><?php echo esc_html($bytes_text); ?></td>
						</tr>
					<?php } ?>
					<?php foreach ($no_result as $id) { ?>
						<?php
                        $title = get_the_title($id);
					    $file = get_post_meta($id, '_wp_attached_file', true);
					    ?>
						<tr class="uams-mra-no-result">
							<td>
								<strong><a href="<?php echo esc_url((string) get_edit_post_link($id)); ?>"><?php echo esc_html($title !== '' ? $title : __('(no title)', 'uams-mra')); ?></a></strong>
								<div class="uams-mra-file"><?php echo esc_html(is_string($file) ? $file : ''); ?></div>
								<div class="uams-mra-meta">ID <?php echo esc_html((string) $id); ?></div>
							</td>
							<td>&mdash;</td>
							<td>&mdash;</td>
							<td><span class="uams-mra-muted"><?php esc_html_e('No scan result', 'uams-mra'); ?></span></td>
							<td><?php echo esc_html($no_result_bytes[$id] ? (string) size_format($no_result_bytes[$id], 1) : __('File missing', 'uams-mra')); ?></td>
						</tr>
					<?php } ?>
				</tbody>
			</table>

			<form method="post" class="uams-mra-danger">
				<?php wp_nonce_field('uams_mra_review'); ?>
				<input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>" />
				<input type="hidden" name="action" value="review" />

				<p class="uams-mra-force">
					<label>
						<input type="checkbox" name="uams_mra_force" value="1" />
						<?php esc_html_e('Also delete the files that still have references or have no scan result.', 'uams-mra'); ?>
					</label>
				</p>

				<button type="submit" name="uams_mra_delete_selection" value="1" class="button button-secondary" id="uams-mra-delete-selection">
					<?php
                    echo esc_html(
                        sprintf(
                            /* translators: 1: number of files, 2: disk space. */
                            __('Delete these %1$s files permanently (%2$s)', 'uams-mra'),
                            number_format_i18n($totals['count']),
                            size_format($totals['bytes'], 1)
                        )
                    );
        ?>
				</button>
			</form>
		</div>
		<?php
    }

    /**
     * Save one file's disposition and note.
     */
    public function ajax_triage(): void
    {
        check_ajax_referer('uams_mra_triage', 'nonce');

        if (! current_user_can(UAMS_MRA_CAP)) {
            $this->send_json_error(['message' => __('You do not have permission to change this.', 'uams-mra')], 403);
        }

        // The file, disposition and note are text.
        /** @var array{id?: string, d?: string, note?: string} $_POST */
        // A missing ID and any other ID that is not an attachment get the same refusal, so the default changes nothing.
        // @pest-mutate-ignore:DecrementInteger
        // @pest-mutate-ignore:IncrementInteger
        $id = isset($_POST['id']) ? absint(wp_unslash($_POST['id'])) : 0;

        if (! $id || get_post_type($id) !== 'attachment') {
            $this->send_json_error(['message' => __('That file no longer exists.', 'uams-mra')], 404);
        }

        // The file, disposition and note are text.
        /** @var array{id?: string, d?: string, note?: string} $_POST */
        // Any text that is not a disposition is stored as none, exactly like an empty one, so the default changes nothing.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        $disposition = isset($_POST['d']) ? sanitize_key(wp_unslash($_POST['d'])) : '';
        $note = isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '';

        $mark = UAMS_MRA_Triage::set($id, $disposition, $note);
        $counts = UAMS_MRA_Triage::counts();

        wp_send_json_success(
            [
                'mark' => $mark,
                'counts' => $counts,
                'deleteLabel' => sprintf(
                    /* translators: 1: number of files, 2: disk space. */
                    __('Delete the %1$s files marked Delete (%2$s)', 'uams-mra'),
                    number_format_i18n($counts['disp']['delete']),
                    size_format($counts['delete_bytes'], 1)
                ),
                'keptNote' => self::marked_kept_note(),
            ]
        );
    }

    /**
     * Begin a scan.
     */
    public function ajax_start(): void
    {
        check_ajax_referer('uams_mra_scan', 'nonce');

        if (! current_user_can(UAMS_MRA_CAP)) {
            $this->send_json_error(['message' => __('You do not have permission to run a scan.', 'uams-mra')], 403);
        }

        $state = UAMS_MRA_Scanner::start();

        if (is_wp_error($state)) {
            $this->send_json_error(['message' => $state->get_error_message()], 409);
        }

        // send_json_error() ends the request, so only a state reaches this line.
        /** @var array<string, mixed> $state */
        wp_send_json_success($this->progress($state));
    }

    /**
     * Advance the scan by one batch.
     */
    public function ajax_step(): void
    {
        check_ajax_referer('uams_mra_scan', 'nonce');

        if (! current_user_can(UAMS_MRA_CAP)) {
            $this->send_json_error(['message' => __('You do not have permission to run a scan.', 'uams-mra')], 403);
        }

        $progress = $this->progress(UAMS_MRA_Scanner::step());

        // A scan stopped by a failed read is reported as a failure, never as progress or a clean result.
        if ($progress['error'] !== null) {
            $this->send_json_error($progress, 500);
        }

        wp_send_json_success($progress);
    }

    /**
     * Shape state for the progress UI.
     *
     * @param  array  $state  Scan state.
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    protected function progress($state): array
    {
        // The scan stores its progress as these, numbers possibly as text.
        /** @var array{step?: string, message?: string, processed?: int|string, render_total?: int|string, render_queue?: array<mixed>, finished?: int|string, error?: array{step: string, table: string, message: string, attempts: int}} $state */
        $done = ('done' === ($state['step'] ?? 'done'));

        $detail = '';

        // A state with no step is never the render step, whatever text stands in for it, so the default changes nothing.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        if ('render' === ($state['step'] ?? '')) {
            // number_format_i18n() and the subtraction convert a numeric string the same way, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $total = (int) ($state['render_total'] ?? 0);
            $remaining = count((array) ($state['render_queue'] ?? []));
            $detail = sprintf(
                /* translators: 1: pages handled so far, 2: total pages queued. */
                __('%1$s of %2$s pages read', 'uams-mra'),
                number_format_i18n(max(0, $total - $remaining)),
                number_format_i18n($total)
            );
        }

        return [
            'step' => $state['step'] ?? 'done',
            'message' => $state['message'] ?? '',
            'processed' => (int) ($state['processed'] ?? 0),
            'detail' => $detail,
            'done' => $done,
            'summary' => $done ? UAMS_MRA_Store::summary() : null,
            'error' => isset($state['error']) ? ['step' => $state['error']['step'], 'table' => $state['error']['table']] : null,
        ];
    }

    /* ---------------------------------------------------------------------
     * Export
     * ------------------------------------------------------------------ */

    /**
     * Name a CSV download after this site and the day.
     *
     * @param  string  $before  Text placed ahead of the host, ending in a hyphen, or empty.
     * @param  string  $after  Text placed ahead of the date, ending in a hyphen, or empty.
     */
    protected static function csv_filename(string $before, string $after): string
    {
        // wp_parse_url() returns text for a site address with a host, and sanitize_file_name() reads the value as text, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        return 'uams-media-audit-'.$before.sanitize_file_name((string) wp_parse_url(home_url(), PHP_URL_HOST)).'-'.$after.gmdate('Ymd').'.csv';
    }

    /**
     * Answer an AJAX request with an error and stop.
     *
     * Kept apart so a test can read the status a handler asked for: WordPress sends the status only while no output has gone out, and the test runner has printed before the first test.
     *
     * @param  array<string, mixed>  $data  The error payload.
     * @param  int  $status  The HTTP status to send.
     */
    protected function send_json_error(array $data, int $status): void
    {
        wp_send_json_error($data, $status);
    }

    /**
     * Send the headers of a CSV download.
     */
    protected function send_csv_headers(string $filename): void
    {
        $this->send_no_cache_headers();
        $this->send_header('Content-Type: text/csv; charset=utf-8');
        $this->send_header('Content-Disposition: attachment; filename='.$filename);
    }

    /**
     * Ask the browser not to cache the response.
     *
     * Kept apart for the same reason as `send_header()`.
     */
    protected function send_no_cache_headers(): void
    {
        // A test replaces this method to see it asked for, and PHP will not report a sent header in the test runner, so no test can see this call go missing.
        nocache_headers();
    }

    /**
     * Send one response header.
     *
     * Kept apart so a test can read the headers a download sends: PHP will not report a header once the test runner has printed its banner.
     */
    protected function send_header(string $line): void
    {
        // A test replaces this method to read the line, and PHP will not report a sent header in the test runner, so no test can see this call go missing.
        header($line);
    }

    /**
     * Stream results as CSV.
     */
    public function export_csv(): void
    {
        if (! current_user_can(UAMS_MRA_CAP)) {
            wp_die(esc_html__('You do not have permission to export this report.', 'uams-mra'));
        }

        check_admin_referer('uams_mra_export');

        global $wpdb;
        /** @var wpdb $wpdb */

        // The link carries the view, tier, decision and search on screen, so this reads the same rows as the list.
        $query = UAMS_MRA_List_Table::build_query();
        /** @var literal-string $where */
        $where = $query['where'];

        $this->send_csv_headers(self::csv_filename('', UAMS_MRA_List_Table::current_view().'-'));

        /** @var resource $out */
        $out = fopen('php://output', 'w');

        fputcsv(
            $out,
            [
                'attachment_id',
                'title',
                'file',
                'url',
                'mime',
                'uploaded',
                'bytes',
                'human_size',
                'attached_to',
                'parent_status',
                'reference_count',
                'strong_reference_count',
                'references',
                'page_check',
                'page_check_note',
                'page_checked_url',
                'page_checked_at',
                'tier',
                'decision',
                'note',
            ],
            ',',
            '"',
            ''
        );

        $offset = 0;

        do {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the WHERE fragment is assembled from literals in `UAMS_MRA_List_Table::where_for_view()`, `UAMS_MRA_Triage::tier_where()` or a fixed map, and user text reaches the query only through `%s` placeholders in `$params`.
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            /** @var list<array<string, string>> $rows */
            $rows = $wpdb->get_results(
                $wpdb->prepare("SELECT * FROM %i WHERE {$where} ORDER BY bytes DESC, attachment_id DESC LIMIT 500 OFFSET %d", UAMS_MRA_Store::results_table(), ...[...$query['params'], $offset]),
                ARRAY_A
            );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            /** @var array<int> $attachment_ids */
            $attachment_ids = wp_list_pluck($rows, 'attachment_id');
            update_meta_cache('post', $attachment_ids);

            foreach ($rows as $row) {
                // The ID is read as a number wherever it is used, so the cast changes nothing.
                // @pest-mutate-ignore:RemoveIntegerCast
                $mark = UAMS_MRA_Triage::get((int) $row['attachment_id']);
                // The ID is read as a number wherever it is used, so the cast changes nothing.
                // @pest-mutate-ignore:RemoveIntegerCast
                /** @var list<object{source_type: string, source_id: string, source_label: string}> $refs */
                $refs = UAMS_MRA_Store::get_refs((int) $row['attachment_id'], 10);
                $labels = [];
                foreach ($refs as $ref) {
                    $labels[] = $ref->source_type.' #'.$ref->source_id.' '.$ref->source_label;
                }

                fputcsv(
                    $out,
                    [
                        $row['attachment_id'],
                        $row['title'],
                        $row['file'],
                        // The ID is read as a number wherever it is used, so the cast changes nothing.
                        // @pest-mutate-ignore:RemoveIntegerCast
                        wp_get_attachment_url((int) $row['attachment_id']),
                        $row['mime'],
                        $row['post_date'],
                        $row['bytes'],
                        // size_format() converts a numeric string the same way, so the cast changes nothing.
                        // @pest-mutate-ignore:RemoveIntegerCast
                        size_format((int) $row['bytes'], 1),
                        // The ID is read as a number wherever it is used, so the cast changes nothing.
                        // @pest-mutate-ignore:RemoveIntegerCast
                        $row['parent_id'] ? $row['parent_id'].' '.get_the_title((int) $row['parent_id']) : '',
                        $row['parent_status'],
                        $row['ref_count'],
                        $row['ref_count_strict'],
                        implode(' | ', $labels),
                        $row['render_state'],
                        $row['render_note'],
                        $row['render_url'],
                        (isset($row['render_checked_at']) && $row['render_checked_at'] !== '0000-00-00 00:00:00') ? $row['render_checked_at'] : '',
                        UAMS_MRA_Triage::tier($row),
                        $mark['d'],
                        $mark['n'],
                    ],
                    ',',
                    '"',
                    ''
                );
            }

            $offset += 500;
        } while (count($rows) === 500);

        // PHP closes the stream at exit, so closing it first changes nothing.
        // PHP closes the stream at exit, so no test can see this call go missing.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($out);
        exit;
    }

    /* ---------------------------------------------------------------------
     * Render
     * ------------------------------------------------------------------ */

    /**
     * Output the admin page.
     */
    public function render(): void
    {
        $this->flash_notice();

        // The action is text.
        /** @var array{action?: string} $_GET */
        // Any text other than the action name shows the main screen, as an empty one does, so the default changes nothing.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : '';

        if ($action === 'review') {
            $this->render_review();

            return;
        }

        $state = UAMS_MRA_Scanner::get_state();
        $summary = UAMS_MRA_Store::summary();
        /** @var array<string, int|string> $settings */
        $settings = uams_mra_settings();
        // A stored number is printed as the same digits, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $setting_text = static fn (string $key): string => (string) $settings[$key];
        $scanned = ! empty($state['finished']);
        $view = UAMS_MRA_List_Table::current_view();

        // The search text is text.
        /** @var array{s?: string} $_REQUEST */
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $search_term = isset($_REQUEST['s']) ? sanitize_text_field(wp_unslash($_REQUEST['s'])) : '';

        $triage = $scanned ? UAMS_MRA_Triage::counts(UAMS_MRA_List_Table::where_for_view($view)) : [];

        $table = new UAMS_MRA_List_Table;
        $table->prepare_items();
        ?>
		<div class="wrap uams-mra-wrap">
			<h1><?php esc_html_e('Media Audit', 'uams-mra'); ?></h1>

			<?php settings_errors('uams-mra'); ?>

			<?php if (isset($state['error']) && is_string($state['message'] ?? null)) { ?>
				<div class="notice notice-error"><p><?php echo esc_html($state['message']); ?></p></div>
			<?php } ?>

			<p class="uams-mra-intro">
				<?php esc_html_e('Scans every post, custom field, theme setting, widget, and menu on this site, then reports which media files nothing points to. Nothing is deleted until you choose to delete it.', 'uams-mra'); ?>
			</p>

			<div class="uams-mra-panel">
				<div class="uams-mra-panel-head">
					<div>
						<h2><?php esc_html_e('Scan', 'uams-mra'); ?></h2>
						<p class="uams-mra-muted">
							<?php
                            if ($scanned) {
                                /** @var int|string $finished */
                                $finished = $state['finished'];
                                printf(
                                    /* translators: %s: human readable time difference. */
                                    esc_html__('Last scanned %s ago.', 'uams-mra'),
                                    // human_time_diff() subtracts the value, which converts stored text to a number the same way, so the cast changes nothing.
                                    // @pest-mutate-ignore:RemoveIntegerCast
                                    esc_html(human_time_diff((int) $finished))
                                );
                            } else {
                                esc_html_e('No scan has finished yet.', 'uams-mra');
                            }
        ?>
						</p>
					</div>
					<button type="button" class="button button-primary" id="uams-mra-scan">
						<?php echo $scanned ? esc_html__('Scan again', 'uams-mra') : esc_html__('Start scan', 'uams-mra'); ?>
					</button>
				</div>

				<div id="uams-mra-progress" class="uams-mra-progress" hidden>
					<div class="uams-mra-bar"><span></span></div>
					<p id="uams-mra-progress-text" role="status" aria-live="polite"></p>
				</div>
			</div>

			<?php if ($scanned && ! empty($summary['total'])) { ?>
				<div class="uams-mra-stats">
					<?php
                    $cards = [
                        [__('Media files', 'uams-mra'), number_format_i18n($summary['total']), size_format($summary['total_bytes'], 1)],
                        [__('Not attached', 'uams-mra'), number_format_i18n($summary['unattached']), ''],
                        [__('Not referenced', 'uams-mra'), number_format_i18n($summary['unreferenced']), size_format($summary['unreferenced_bytes'], 1)],
                        [__('Safe to review first', 'uams-mra'), number_format_i18n($summary['orphaned']), size_format($summary['orphaned_bytes'], 1)],
                    ];
			    foreach ($cards as $card) {
			        ?>
						<div class="uams-mra-stat">
							<span class="uams-mra-stat-label"><?php echo esc_html($card[0]); ?></span>
							<strong class="uams-mra-stat-value"><?php echo esc_html($card[1]); ?></strong>
							<?php if ($card[2]) { ?>
								<span class="uams-mra-muted"><?php echo esc_html($card[2]); ?></span>
							<?php } ?>
						</div>
					<?php } ?>
				</div>
			<?php } ?>

			<?php if ($scanned && ! empty($summary['total']) && $triage !== []) { ?>
				<h2 class="uams-mra-settings-heading"><?php esc_html_e('Triage', 'uams-mra'); ?></h2>
				<p class="uams-mra-muted uams-mra-tier-intro">
					<?php esc_html_e('Every file gets a tier from the scan and a decision from you. Decisions are stored on the file itself, so they survive the next scan and everyone with access sees the same marks.', 'uams-mra'); ?>
					<br />
					<?php esc_html_e('These counts cover the filter selected below, not the whole library.', 'uams-mra'); ?>
				</p>

				<div class="uams-mra-tiers">
					<?php
			        $current_tier = UAMS_MRA_List_Table::current_tier();
			    foreach (UAMS_MRA_Triage::tiers() as $key => $tier) {
			        $url = add_query_arg(
			            [
			                'view' => $view,
			                'tier' => ($current_tier === $key) ? false : $key,
			            ],
			            menu_page_url(self::SLUG, false)
			        );
			        ?>
						<a class="uams-mra-tier-card uams-mra-tier-<?php echo esc_attr($key); ?><?php echo $current_tier === $key ? ' is-current' : ''; ?>"
							href="<?php echo esc_url($url); ?>">
							<span class="uams-mra-tier-name"><?php echo esc_html($tier['label']); ?></span>
							<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($triage['tier'][$key])); ?></strong>
							<span class="uams-mra-muted"><?php echo esc_html($tier['desc']); ?></span>
						</a>
					<?php } ?>
				</div>

				<form method="get" class="uams-mra-filters">
					<input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>" />
					<input type="hidden" name="view" value="<?php echo esc_attr($view); ?>" />

					<label for="uams-mra-filter-tier" class="screen-reader-text"><?php esc_html_e('Filter by tier', 'uams-mra'); ?></label>
					<select name="tier" id="uams-mra-filter-tier">
						<option value=""><?php esc_html_e('Every tier', 'uams-mra'); ?></option>
						<?php foreach (UAMS_MRA_Triage::tiers() as $key => $tier) { ?>
							<option value="<?php echo esc_attr($key); ?>" <?php selected(UAMS_MRA_List_Table::current_tier(), $key); ?>>
								<?php echo esc_html($tier['label']); ?>
							</option>
						<?php } ?>
					</select>

					<label for="uams-mra-filter-disp" class="screen-reader-text"><?php esc_html_e('Filter by decision', 'uams-mra'); ?></label>
					<select name="disp" id="uams-mra-filter-disp">
						<option value=""><?php esc_html_e('Any decision', 'uams-mra'); ?></option>
						<option value="none" <?php selected(UAMS_MRA_List_Table::current_disposition(), 'none'); ?>>
							<?php
			            /* translators: %s: number of files. */
			            echo esc_html(sprintf(__('Undecided (%s)', 'uams-mra'), number_format_i18n($triage['none'])));
			    ?>
						</option>
						<?php foreach (UAMS_MRA_Triage::dispositions() as $key => $label) { ?>
							<option value="<?php echo esc_attr($key); ?>" <?php selected(UAMS_MRA_List_Table::current_disposition(), $key); ?>>
								<?php echo esc_html($label.' ('.number_format_i18n($triage['disp'][$key]).')'); ?>
							</option>
						<?php } ?>
					</select>

					<?php submit_button(__('Filter', 'uams-mra'), 'secondary', '', false); ?>

					<?php if (UAMS_MRA_List_Table::current_tier() || UAMS_MRA_List_Table::current_disposition()) { ?>
						<a class="button-link" href="<?php echo esc_url(add_query_arg('view', $view, menu_page_url(self::SLUG, false))); ?>">
							<?php esc_html_e('Clear filters', 'uams-mra'); ?>
						</a>
					<?php } ?>
				</form>
			<?php } ?>

			<form method="post" id="uams-mra-results-form">
				<?php
			    wp_nonce_field('bulk-media_items');
        echo '<input type="hidden" name="page" value="'.esc_attr(self::SLUG).'" />';
        echo '<input type="hidden" name="view" value="'.esc_attr($view).'" />';
        $table->views();
        $table->search_box(__('Search media', 'uams-mra'), 'uams-mra-search');
        $table->display();
        ?>

				<p class="uams-mra-force">
					<label>
						<input type="checkbox" name="uams_mra_force" value="1" />
						<?php esc_html_e('Also delete files that still have references or have no scan result. Leave this off unless you have checked each one.', 'uams-mra'); ?>
					</label>
				</p>

				<?php
                if ($triage !== []) {
                    // The button acts on every marked file in the library, so its number does not follow the view.
                    $marked = UAMS_MRA_Triage::counts();
                    ?>
					<p class="uams-mra-marked"<?php echo $marked['disp']['delete'] > 0 ? '' : ' hidden'; ?>>
						<button type="submit" name="uams_mra_delete_marked" value="1" id="uams-mra-delete-marked" class="button button-secondary">
							<?php
                    /* translators: 1: number of files, 2: disk space. */
                    echo esc_html(sprintf(__('Delete the %1$s files marked Delete (%2$s)', 'uams-mra'), number_format_i18n($marked['disp']['delete']), size_format($marked['delete_bytes'], 1)));
                    ?>
						</button>
						<span class="uams-mra-muted">
							<?php esc_html_e('Acts on every file marked Delete in the whole library, not only the files listed here, and not on the checkboxes above.', 'uams-mra'); ?>
							<span id="uams-mra-marked-kept"><?php echo esc_html(self::marked_kept_note()); ?></span>
						</span>
					</p>
				<?php } ?>
			</form>

			<?php
            $export_url = admin_url('admin-post.php?'.http_build_query([
                'action' => 'uams_mra_export',
                'view' => $view,
                'tier' => UAMS_MRA_List_Table::current_tier(),
                'disp' => UAMS_MRA_List_Table::current_disposition(),
                's' => $search_term,
            ]));
        ?>
			<p>
				<a class="button" href="<?php echo esc_url(wp_nonce_url($export_url, 'uams_mra_export')); ?>">
					<?php esc_html_e('Download this list as CSV', 'uams-mra'); ?>
				</a>
			</p>

			<?php if ($scanned && ! empty($summary['total'])) { ?>
				<h2 class="uams-mra-settings-heading"><?php esc_html_e('Archive and delete', 'uams-mra'); ?></h2>
				<p class="uams-mra-muted uams-mra-tier-intro">
					<?php esc_html_e('Gather a set of files, look at it as one list, then download it as a zip and delete it. The zip is what makes the deletion reversible, so build it first.', 'uams-mra'); ?>
				</p>

				<div class="uams-mra-select">
					<form method="post" class="uams-mra-select-card">
						<?php wp_nonce_field('uams_mra_select'); ?>
						<input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>" />
						<input type="hidden" name="view" value="<?php echo esc_attr($view); ?>" />
						<input type="hidden" name="tier" value="<?php echo esc_attr(UAMS_MRA_List_Table::current_tier()); ?>" />
						<input type="hidden" name="disp" value="<?php echo esc_attr(UAMS_MRA_List_Table::current_disposition()); ?>" />
						<input type="hidden" name="s" value="<?php echo esc_attr($search_term); ?>" />

						<h3><?php esc_html_e('Everything matching this filter', 'uams-mra'); ?></h3>
						<p class="uams-mra-muted">
							<?php
                    $filtered = $table->get_pagination_arg('total_items');
			    echo esc_html(
			        $filtered > UAMS_MRA_Selection::MAX
			            /* translators: 1: most files one selection holds, 2: number of files. */
			            ? sprintf(__('The %1$s largest of the %2$s files currently filtered. One selection holds no more than that.', 'uams-mra'), number_format_i18n(UAMS_MRA_Selection::MAX), number_format_i18n($filtered))
			            /* translators: %s: number of files. */
			            : sprintf(__('All %s files currently filtered, not just the ones on this page.', 'uams-mra'), number_format_i18n($filtered))
			    );
			    ?>
						</p>
						<button type="submit" name="uams_mra_select_filter" value="1" class="button button-primary">
							<?php esc_html_e('Review these files', 'uams-mra'); ?>
						</button>
					</form>

					<form method="post" class="uams-mra-select-card">
						<?php wp_nonce_field('uams_mra_select'); ?>
						<input type="hidden" name="page" value="<?php echo esc_attr(self::SLUG); ?>" />

						<h3><?php esc_html_e('A list from somewhere else', 'uams-mra'); ?></h3>
						<p class="uams-mra-muted">
							<?php esc_html_e('Paste attachment IDs, filenames, or URLs from a content audit — one per line or comma separated. Anything that matches nothing is reported rather than skipped quietly.', 'uams-mra'); ?>
						</p>
						<textarea name="pasted" rows="4" class="large-text code" placeholder="1215&#10;stroke-program-issue-4.pdf&#10;https://example.org/wp-content/uploads/2024/01/photo.jpg"></textarea>
						<button type="submit" name="uams_mra_select_text" value="1" class="button">
							<?php esc_html_e('Review this list', 'uams-mra'); ?>
						</button>
					</form>
				</div>
			<?php } ?>

			<h2 class="uams-mra-settings-heading"><?php esc_html_e('Scan settings', 'uams-mra'); ?></h2>

			<form method="post">
				<?php wp_nonce_field('uams_mra_settings'); ?>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e('Where to look', 'uams-mra'); ?></th>
							<td>
								<fieldset>
									<label><input type="checkbox" name="include_numeric_meta" value="1" <?php checked($settings['include_numeric_meta']); ?> /> <?php esc_html_e('Count a custom field that stores only an ID as a reference. Keep this on for ACF and page builder sites.', 'uams-mra'); ?></label><br />
									<label><input type="checkbox" name="include_revisions" value="1" <?php checked($settings['include_revisions']); ?> /> <?php esc_html_e('Count references found in post revisions.', 'uams-mra'); ?></label><br />
									<label><input type="checkbox" name="include_termmeta" value="1" <?php checked($settings['include_termmeta']); ?> /> <?php esc_html_e('Category, tag, and taxonomy fields.', 'uams-mra'); ?></label><br />
									<label><input type="checkbox" name="include_usermeta" value="1" <?php checked($settings['include_usermeta']); ?> /> <?php esc_html_e('User profile fields.', 'uams-mra'); ?></label><br />
									<label><input type="checkbox" name="include_comments" value="1" <?php checked($settings['include_comments']); ?> /> <?php esc_html_e('Comment fields.', 'uams-mra'); ?></label>
									<?php if (is_multisite()) { ?>
										<br /><label><input type="checkbox" name="include_network" value="1" <?php checked($settings['include_network']); ?> /> <?php esc_html_e('Other sites in this network. Slower, but it catches images this site hosts and another site displays.', 'uams-mra'); ?></label>
									<?php } ?>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e('Read the page itself', 'uams-mra'); ?></th>
							<td>
								<fieldset>
									<label><input type="checkbox" name="include_render" value="1" <?php checked($settings['include_render']); ?> /> <?php esc_html_e('After the database scan, open the published page each unexplained file is attached to and look for the file in what the page actually renders.', 'uams-mra'); ?></label>
									<p class="description"><?php esc_html_e('This is the only way to see a file a template lists at render time, a shortcode builds, or a theme file hardcodes -- none of which leave anything in the database to find. It only runs for files that finished the scan with no reference and a published parent, so it is usually a handful of pages. A page that cannot be fetched is reported as unchecked, never as unused.', 'uams-mra'); ?></p>
									<label><?php esc_html_e('Pages per batch', 'uams-mra'); ?> <input type="number" name="batch_render" value="<?php echo esc_attr($setting_text('batch_render')); ?>" min="1" max="25" class="small-text" /></label>
									<label><?php esc_html_e('Most pages per scan', 'uams-mra'); ?> <input type="number" name="render_max_pages" value="<?php echo esc_attr($setting_text('render_max_pages')); ?>" min="1" max="5000" class="small-text" /></label>
									<br /><label><?php esc_html_e('Offsite files compared or rewritten per batch', 'uams-mra'); ?> <input type="number" name="batch_repoint" value="<?php echo esc_attr($setting_text('batch_repoint')); ?>" min="1" max="25" class="small-text" /></label>
									<label><?php esc_html_e('Files downloaded per batch', 'uams-mra'); ?> <input type="number" name="batch_sideload" value="<?php echo esc_attr($setting_text('batch_sideload')); ?>" min="1" max="10" class="small-text" /></label>
									<label><?php esc_html_e('Largest file to pull over (MB)', 'uams-mra'); ?> <input type="number" name="sideload_max_mb" value="<?php echo esc_attr($setting_text('sideload_max_mb')); ?>" min="1" max="2048" class="small-text" /></label>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e('Offsite media', 'uams-mra'); ?></th>
							<td>
								<fieldset>
									<label><input type="checkbox" name="include_offsite" value="1" <?php checked($settings['include_offsite']); ?> /> <?php esc_html_e('While scanning, record uploads URLs that point at another site.', 'uams-mra'); ?></label>
									<p class="description">
										<?php
			                printf(
			                    /* translators: %s: link to the offsite media report. */
			                    esc_html__('Costs nothing extra -- it reads the content the scan is already reading. Results appear under %s. Useful when a site was migrated and its pages still serve media from the host it moved off.', 'uams-mra'),
			                    '<a href="'.esc_url(admin_url('upload.php?page='.self::SLUG_OFFSITE)).'">'.esc_html__('Media > Offsite Media', 'uams-mra').'</a>'
			                );
        ?>
									</p>
								</fieldset>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="extra_paths"><?php esc_html_e('Extra upload paths', 'uams-mra'); ?></label></th>
							<td>
								<textarea id="extra_paths" name="extra_paths" rows="3" class="large-text code"><?php echo esc_textarea($setting_text('extra_paths')); ?></textarea>
								<p class="description"><?php esc_html_e('One path per line. Add the path a CDN or offload plugin rewrites media to, for example media/library. The default uploads path is always checked.', 'uams-mra'); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e('Batch sizes', 'uams-mra'); ?></th>
							<td>
								<label><?php esc_html_e('Posts', 'uams-mra'); ?> <input type="number" name="batch_posts" value="<?php echo esc_attr($setting_text('batch_posts')); ?>" min="10" max="10000" class="small-text" /></label>
								<label><?php esc_html_e('Meta rows', 'uams-mra'); ?> <input type="number" name="batch_meta" value="<?php echo esc_attr($setting_text('batch_meta')); ?>" min="10" max="10000" class="small-text" /></label>
								<label><?php esc_html_e('Index', 'uams-mra'); ?> <input type="number" name="batch_index" value="<?php echo esc_attr($setting_text('batch_index')); ?>" min="10" max="10000" class="small-text" /></label>
								<label><?php esc_html_e('Results', 'uams-mra'); ?> <input type="number" name="batch_finalize" value="<?php echo esc_attr($setting_text('batch_finalize')); ?>" min="10" max="10000" class="small-text" /></label>
								<p class="description"><?php esc_html_e('Lower these if the scan times out on shared hosting.', 'uams-mra'); ?></p>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button(__('Save settings', 'uams-mra'), 'secondary', 'uams_mra_save_settings'); ?>
			</form>
		</div>
		<?php
    }

    /* ---------------------------------------------------------------------
     * Repoint
     * ------------------------------------------------------------------ */

    /**
     * Guard shared by the repoint endpoints.
     */
    protected function repoint_guard(): void
    {
        check_ajax_referer('uams_mra_repoint', 'nonce');

        if (! current_user_can(UAMS_MRA_CAP)) {
            $this->send_json_error(['message' => __('You do not have permission to do this.', 'uams-mra')], 403);
        }
    }

    /**
     * Shape a repoint job for the browser.
     *
     * @param  array  $job  Job.
     * @param  RepointJob  $job
     * @return array<string, mixed>
     */
    protected function repoint_payload($job): array
    {
        // The job stores its counts as these, numbers possibly as text.
        /** @var array{phase?: string, message?: string, total?: int|string, done?: int|string, applied?: int|string, skipped?: int|string, failed?: int|string} $job */
        $done = ('done' === ($job['phase'] ?? 'done'));

        return [
            'phase' => $job['phase'] ?? 'done',
            'message' => $job['message'] ?? '',
            'total' => (int) ($job['total'] ?? 0),
            'progress' => (int) ($job['done'] ?? 0),
            'applied' => (int) ($job['applied'] ?? 0),
            'skipped' => (int) ($job['skipped'] ?? 0),
            'failed' => (int) ($job['failed'] ?? 0),
            'done' => $done,
        ];
    }

    /**
     * Run a repoint entry point, reporting whatever goes wrong.
     *
     * A fatal inside one of these reaches the browser as a dead connection and
     * the screen can only say "something failed", which helps nobody. Catching
     * it here turns it into a message a person can act on or send on.
     *
     * @param  callable(): array<string, mixed>  $work  Returns a job array.
     */
    protected function repoint_respond(callable $work): void
    {
        $this->repoint_guard();

        // Armed before the work starts so a fatal is recorded even though this
        // method never gets to return.
        UAMS_MRA_Repoint::watch_for_fatal(UAMS_MRA_Repoint::next_target());

        try {
            /** @var RepointJob $job */
            $job = $work();

            wp_send_json_success($this->repoint_payload($job));
        } catch (Throwable $throwable) {
            $this->send_json_error(
                [
                    'message' => sprintf(
                        /* translators: 1: error message, 2: file, 3: line. */
                        __('Stopped: %1$s (%2$s line %3$d)', 'uams-mra'),
                        $throwable->getMessage(),
                        basename($throwable->getFile()),
                        $throwable->getLine()
                    ),
                ],
                500
            );
        }
    }

    /**
     * Start the read-only comparison pass.
     */
    public function ajax_repoint_plan(): void
    {
        $this->repoint_respond(['UAMS_MRA_Repoint', 'start_plan']);
    }

    /**
     * Start the rewriting pass.
     */
    public function ajax_repoint_apply(): void
    {
        $resized = ! empty($_POST['resized']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in repoint_guard().

        $this->repoint_respond(
            function () use ($resized): array {
                // Saving a page as anyone else runs it through the content filters,
                // which can change what is on it. See UAMS_MRA_Repoint::rewrite_row().
                if (! current_user_can('unfiltered_html')) {
                    $this->send_json_error(
                        ['message' => __('Rewriting pages needs the unfiltered_html capability, because saving a page as anyone else runs it through the content filter and can change what it holds. Ask a user who has it (on multisite, a network administrator).', 'uams-mra')],
                        403
                    );
                }

                return UAMS_MRA_Repoint::start_apply($resized);
            }
        );
    }

    /**
     * Start pulling missing files into this library.
     */
    public function ajax_repoint_sideload(): void
    {
        $this->repoint_respond(['UAMS_MRA_Repoint', 'start_sideload']);
    }

    /**
     * Run one batch of whichever pass is going.
     */
    public function ajax_repoint_step(): void
    {
        $this->repoint_respond(['UAMS_MRA_Repoint', 'step']);
    }

    /* ---------------------------------------------------------------------
     * Offsite media report
     * ------------------------------------------------------------------ */

    /**
     * Media this site displays but does not host.
     *
     * Read-only on purpose. Nothing here is fetched, rewritten, or deleted --
     * the report exists so the scope of a half-finished migration is visible
     * before anyone decides what to do about it.
     */
    public function render_offsite(): void
    {
        if (! current_user_can(UAMS_MRA_CAP)) {
            return;
        }

        $summary = UAMS_MRA_Store::offsite_summary();

        try {
            $hosts = UAMS_MRA_Store::offsite_hosts();
        } catch (UAMS_MRA_Offsite_Read_Exception $uAMSMRAOffsiteReadException) {
            $this->render_offsite_failure($uAMSMRAOffsiteReadException);

            return;
        }

        // The host and the page number are text.
        /** @var array{host?: string, paged?: string} $_GET */
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- these two read-only view filters change what a screen shows, never stored data, and the screen is behind the capability check above.
        // Text that names no host is cleared by the check below, as an empty one is, so the default changes nothing.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        $host = isset($_GET['host']) ? sanitize_text_field(wp_unslash($_GET['host'])) : '';
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $per_page = 100;

        $valid_hosts = wp_list_pluck($hosts, 'host');
        if (! in_array($host, $valid_hosts, true)) {
            $host = '';
        }

        $total = UAMS_MRA_Store::offsite_file_count($host);

        // Every read is made before anything is printed, so a failed one leaves the error notice alone on the screen.
        try {
            $files = UAMS_MRA_Store::offsite_files($host, $per_page, ($paged - 1) * $per_page);
            $sources = [];
            foreach ($files as $file) {
                $sources[$file['url_hash']] = UAMS_MRA_Store::offsite_sources($file['url_hash'], 6);
            }
            $counts = UAMS_MRA_Repoint::counts();
        } catch (UAMS_MRA_Offsite_Read_Exception|UAMS_MRA_Scan_Read_Exception $failure) {
            $this->render_offsite_failure($failure);

            return;
        }

        // Paging starts at a count above one, so a lower floor or a float count changes nothing.
        // @pest-mutate-ignore:DecrementInteger,RemoveIntegerCast
        $pages = max(1, (int) ceil($total / $per_page));
        ?>
		<div class="wrap uams-mra">
			<h1><?php esc_html_e('Offsite Media', 'uams-mra'); ?></h1>

			<p class="uams-mra-lede">
				<?php esc_html_e('Media this site displays but does not host: uploads URLs stored in your content, custom fields, or settings that point at another site. A site part-way through a migration keeps serving files from the host it moved off, which is fine until that host goes away.', 'uams-mra'); ?>
			</p>

			<?php if (empty($summary['hits'])) { ?>
				<div class="notice notice-info inline">
					<p>
						<?php
                        printf(
                            /* translators: %s: link to the media audit screen. */
                            esc_html__('No offsite media found. This report is filled in by the media scan -- run one from %s if you have not yet.', 'uams-mra'),
                            '<a href="'.esc_url(admin_url('upload.php?page='.self::SLUG)).'">'.esc_html__('Media Audit', 'uams-mra').'</a>'
                        );
			    ?>
					</p>
				</div>
			</div>
			<?php return;
			} ?>

			<div class="uams-mra-cards">
				<div class="uams-mra-card">
					<span class="uams-mra-stat-label"><?php esc_html_e('Offsite files', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($summary['files'])); ?></strong>
				</div>
				<div class="uams-mra-card">
					<span class="uams-mra-stat-label"><?php esc_html_e('Places they are stored', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($summary['hits'])); ?></strong>
				</div>
				<div class="uams-mra-card">
					<span class="uams-mra-stat-label"><?php esc_html_e('Hosts', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($summary['hosts'])); ?></strong>
				</div>
				<div class="uams-mra-card">
					<span class="uams-mra-stat-label"><?php esc_html_e('Already in this library by name', 'uams-mra'); ?></span>
					<strong class="uams-mra-stat-value"><?php echo esc_html(number_format_i18n($summary['with_local'])); ?></strong>
					<span class="uams-mra-muted"><?php esc_html_e('A local file shares the filename. It may or may not be the same document.', 'uams-mra'); ?></span>
				</div>
			</div>

			<p>
				<?php foreach ($hosts as $row) { ?>
					<?php
			        // number_format_i18n() reads the count as a number either way, so the cast changes nothing.
			        // @pest-mutate-ignore:RemoveIntegerCast
			        $host_files = (int) $row['files'];
				    ?>
					<a class="button<?php echo $host === $row['host'] ? ' button-primary' : ''; ?>"
						href="<?php echo esc_url(add_query_arg(['page' => self::SLUG_OFFSITE, 'host' => $host === $row['host'] ? false : $row['host']], admin_url('upload.php'))); ?>">
						<?php echo esc_html($row['host']); ?>
						<span class="uams-mra-muted">(<?php echo esc_html(number_format_i18n($host_files)); ?>)</span>
					</a>
				<?php } ?>

				<a class="button" style="float:right"
					href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=uams_mra_offsite_export&host='.rawurlencode($host)), 'uams_mra_offsite_export')); ?>">
					<?php esc_html_e('Export CSV', 'uams-mra'); ?>
				</a>
			</p>

			<?php
        $applied = UAMS_MRA_Repoint::applied_counts();
        /** @var array<string, string> $verdicts */
        $verdicts = UAMS_MRA_Repoint::verdicts();
        /** @var list<int> $planned_files */
        $planned_files = wp_list_pluck($counts, 'files');
        $planned = array_sum($planned_files);
        /** @var string $version */
        $version = UAMS_MRA_VERSION;
        // Freshly pulled files are eligible exactly like a byte-identical
        // match, so the button has to count them. Reading only "identical"
        // left the screen with no way to repoint what it had just
        // downloaded, short of running the whole comparison again.
        $ready = 0;
        $ready_rows = 0;

        foreach (UAMS_MRA_Repoint::eligible_verdicts() as $verdict) {
            // The counts are already integers, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $ready += (int) ($counts[$verdict]['files'] ?? 0);
            // The counts are already integers, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $ready_rows += (int) ($counts[$verdict]['rows'] ?? 0);
        }
        // The counts are already integers, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $resized = (int) ($counts['resized']['files'] ?? 0);
        $resized_rows = $counts['resized']['rows'] ?? 0;
        // The button says what pressing it covers, with the resized box either way; the script swaps the two.
        $apply_label = static fn (int $files, int $rows): string => sprintf(
            /* translators: 1: files, 2: stored URLs. */
            __('Repoint %1$s files (%2$s stored URLs)', 'uams-mra'),
            number_format_i18n($files),
            number_format_i18n($rows)
        );
        $label = $apply_label($ready, $ready_rows);
        $label_resized = $apply_label($ready + $resized, $ready_rows + $resized_rows);
        ?>
			<?php $stale = UAMS_MRA_Store::offsite_needs_rescan(); ?>

			<div class="uams-mra-repoint" id="uams-mra-repoint">
				<h2>
					<?php esc_html_e('Repoint what this library already has', 'uams-mra'); ?>
					<span class="uams-mra-muted" style="font-weight:normal;font-size:13px">
						<?php
                    /* translators: %s: plugin version. */
                    printf(esc_html__('plugin v%s', 'uams-mra'), esc_html($version));
        ?>
					</span>
				</h2>

				<?php /** @var array{message?: string, file?: string, line?: int|string, context?: string} $fatal */ $fatal = UAMS_MRA_Repoint::last_fatal(); ?>

				<?php if (! empty($fatal['message'])) { ?>
					<div class="notice notice-error inline">
						<p><strong><?php esc_html_e('The last attempt died. This is what killed it:', 'uams-mra'); ?></strong></p>
						<p><code><?php echo esc_html($fatal['message']); ?></code></p>
						<p class="uams-mra-muted">
							<?php
                                // The stored file name is already text, so the cast changes nothing.
                                // @pest-mutate-ignore:RemoveStringCast
                                $fatal_file = basename((string) ($fatal['file'] ?? ''));
				    // The stored line is joined into text, so the cast changes nothing.
				    // @pest-mutate-ignore:RemoveIntegerCast
				    $fatal_line = (int) ($fatal['line'] ?? 0);
				    echo esc_html($fatal_file.' line '.$fatal_line);
				    ?>
							<?php if (! empty($fatal['context'])) { ?>
								<br /><?php esc_html_e('While handling:', 'uams-mra'); ?> <code><?php echo esc_html($fatal['context']); ?></code>
							<?php } ?>
						</p>
					</div>
				<?php } ?>

				<?php if ($stale) { ?>

					<?php // No buttons at all here. A stale report can only mislead.?>
					<div class="notice notice-warning inline">
						<p>
							<?php
            printf(
                /* translators: %s: link to the media audit screen. */
                esc_html__('This report was built by an older version of the plugin and does not record which database row each URL sits in, so nothing here can be rewritten yet. Run a scan from %s and come back.', 'uams-mra'),
                '<a href="'.esc_url(admin_url('upload.php?page='.self::SLUG)).'">'.esc_html__('Media Audit', 'uams-mra').'</a>'
            );
				    ?>
						</p>
					</div>

				<?php } else { ?>

				<p class="uams-mra-muted">
					<?php esc_html_e('Where a file of the same name is already in this library, the stored URL can be rewritten to point at it. Nothing is downloaded and no attachment is created. The comparison below only reads -- it fetches each offsite file and checks its size against the local copy, and changes nothing until you say so.', 'uams-mra'); ?>
				</p>

				<p>
					<button type="button" class="button" id="uams-mra-repoint-plan"><?php echo $planned ? esc_html__('Compare again', 'uams-mra') : esc_html__('Compare with this library', 'uams-mra'); ?></button>
					<span class="uams-mra-repoint-status" id="uams-mra-repoint-status"></span>
				</p>

				<?php if ($planned) { ?>
					<table class="widefat striped uams-mra-verdicts">
						<tbody>
						<?php foreach ($verdicts as $key => $desc) { ?>
							<?php if (empty($counts[$key]['files'])) {
							    continue;
							} ?>
							<tr>
								<td style="width:7em"><strong><?php echo esc_html(number_format_i18n($counts[$key]['files'])); ?></strong></td>
								<td style="width:9em"><code><?php echo esc_html($key); ?></code></td>
								<td><?php echo esc_html($desc); ?></td>
							</tr>
						<?php } ?>
						</tbody>
					</table>

					<?php
                    // The counts are already integers, so the cast changes nothing.
                    // @pest-mutate-ignore:RemoveIntegerCast
                    $nolocal = (int) ($counts['nolocal']['files'] ?? 0);
				    if ($nolocal) {
				        ?>
						<p>
							<button type="button" class="button" id="uams-mra-repoint-sideload" data-count="<?php
				                // esc_attr() converts a number to text itself, so the cast changes nothing.
				                // @pest-mutate-ignore:RemoveStringCast
				                echo esc_attr((string) $nolocal);
				        ?>">
								<?php
				            printf(
				                /* translators: %s: number of files. */
				                esc_html__('Pull %s missing files into this library', 'uams-mra'),
				                esc_html(number_format_i18n($nolocal))
				            );
				        ?>
							</button>
						</p>
						<p class="uams-mra-muted">
							<?php esc_html_e('Downloads the original behind each URL -- not the thumbnail a page happens to ask for -- so one upload covers every size, and WordPress regenerates the rest. Each file is put through the same upload checks as the media screen. This adds files; it rewrites nothing until you repoint afterwards.', 'uams-mra'); ?>
						</p>
					<?php } ?>

					<?php if ($ready || $resized) { ?>
						<p>
							<?php if ($resized) { ?>
								<label>
									<input type="checkbox" id="uams-mra-repoint-resized" />
									<?php
				            printf(
				                /* translators: %s: number of weaker matches. */
				                esc_html__('Also repoint the %s resized matches', 'uams-mra'),
				                esc_html(number_format_i18n($resized))
				            );
							    ?>
								</label><br />
							<?php } ?>

							<button type="button" class="button button-primary" id="uams-mra-repoint-apply"
								data-ready="<?php
							        // esc_attr() converts a number to text itself, so the cast changes nothing.
							        // @pest-mutate-ignore:RemoveStringCast
							        echo esc_attr((string) $ready);
					    ?>"
								data-label="<?php echo esc_attr($label); ?>"
								data-label-resized="<?php echo esc_attr($label_resized); ?>">
								<?php echo esc_html($label); ?>
							</button>
						</p>
						<p class="uams-mra-muted">
							<?php esc_html_e('Pages are saved through the editor, so the previous content is kept as a revision. Custom fields and options are written directly and have no revision -- take a database backup first. Revisions themselves are never rewritten.', 'uams-mra'); ?>
						</p>
					<?php } ?>
				<?php } ?>

				<?php if (! empty($applied['applied']) || ! empty($applied['failed'])) { ?>
					<p class="uams-mra-muted">
						<?php
					    printf(
					        /* translators: 1: rewritten, 2: left alone, 3: failed. */
					        esc_html__('Already done: %1$s rewritten, %2$s left alone, %3$s failed. Rescan to see the report rebuilt.', 'uams-mra'),
					        esc_html(number_format_i18n($applied['applied'])),
					        esc_html(number_format_i18n($applied['skipped'])),
					        esc_html(number_format_i18n($applied['failed']))
					    );
				    ?>
					</p>
				<?php } ?>

				<?php } ?>
			</div>

			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e('File', 'uams-mra'); ?></th>
						<th scope="col" style="width:14em"><?php esc_html_e('Host', 'uams-mra'); ?></th>
						<th scope="col" style="width:12em"><?php esc_html_e('Local copy by name', 'uams-mra'); ?></th>
						<th scope="col"><?php esc_html_e('Stored in', 'uams-mra'); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ($files as $file) { ?>
					<tr>
						<td>
							<a href="<?php echo esc_url($file['url']); ?>" target="_blank" rel="noopener"><code><?php echo esc_html($file['base_norm']); ?></code></a>
							<div class="uams-mra-muted"><?php echo esc_html($file['url']); ?></div>
						</td>
						<td><?php echo esc_html($file['host']); ?></td>
						<td>
							<?php if (! empty($file['local_ids'])) { ?>
								<span class="uams-mra-badge uams-mra-badge-info"><?php esc_html_e('Yes', 'uams-mra'); ?></span>
								<span class="uams-mra-muted">#<?php echo esc_html($file['local_ids']); ?></span>
							<?php } else { ?>
								<span class="uams-mra-badge uams-mra-badge-warn"><?php esc_html_e('No', 'uams-mra'); ?></span>
							<?php } ?>
						</td>
						<td>
							<?php
				        $shown = $sources[$file['url_hash']];

				    foreach ($shown as $index => $source) {
				        if ($index) {
				            echo '<br />';
				        }
				        echo wp_kses_post($this->offsite_source_line($source));
				    }

				    // Subtracting converts stored text to a number anyway, so the cast changes nothing.
				    // @pest-mutate-ignore:RemoveIntegerCast
				    $extra = (int) $file['hits'] - count($shown);
				    if ($extra > 0) {
				        echo ' <span class="uams-mra-muted">';
				        printf(
				            /* translators: %s: number of further places the URL is stored. */
				            esc_html__('and %s more', 'uams-mra'),
				            esc_html(number_format_i18n($extra))
				        );
				        echo '</span>';
				    }
				    ?>
						</td>
					</tr>
				<?php } ?>
				</tbody>
			</table>

			<?php if ($pages > 1) { ?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<?php
				        echo wp_kses_post(
				            paginate_links(
				                [
				                    'base' => add_query_arg('paged', '%#%'),
				                    // The base holds no format placeholder, so paginate_links() never reads the format and no test can see this item go missing.
				                    'format' => '',
				                    'current' => $paged,
				                    'total' => $pages,
				                    'prev_text' => '&laquo;',
				                    'next_text' => '&raquo;',
				                ]
				            )
				        );
			    ?>
					</div>
				</div>
			<?php } ?>

			<h2><?php esc_html_e('What to do with this', 'uams-mra'); ?></h2>
			<p class="uams-mra-muted">
				<?php esc_html_e('A URL listed here is stored in the database, so it can be rewritten once the file lives in this library. A file the theme prints at render time will not appear here at all -- the page check on the Media Audit screen is the only thing that can see those. Nothing on this screen changes anything: pulling the files over is a separate step, and it edits post content.', 'uams-mra'); ?>
			</p>
		</div>
		<?php
    }

    /**
     * One "stored in" entry, with a way to go and look at it.
     *
     * Working through this report means opening the page a URL sits on, so the
     * label carries the two links that saves: the page as a visitor sees it, and
     * the editor. Sources that are not a post -- an option, say -- have neither,
     * and get the label alone rather than a link to nowhere.
     *
     * @param  array  $source  Row from offsite_sources().
     * @param  array{source_type: string, source_id: numeric-string, source_label: string}  $source
     * @return string HTML.
     */
    protected function offsite_source_line(array $source)
    {
        // The stored label is already text, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $label = esc_html(html_entity_decode((string) $source['source_label'], ENT_QUOTES, 'UTF-8'));
        // Every use reads the ID as a number, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        $id = (int) $source['source_id'];
        // The type comes from the database as text, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $type = (string) $source['source_type'];

        if (! in_array($type, ['content', 'postmeta', 'revision', 'revision_meta'], true) || ! $id) {
            return $label;
        }

        $post = get_post($id);

        if (! $post) {
            return $label;
        }

        $links = [];

        $view = get_permalink($post);

        if ($view) {
            $links[] = '<a href="'.esc_url($view).'" target="_blank" rel="noopener">'.esc_html__('View', 'uams-mra').'</a>';
        }

        $edit = get_edit_post_link($post->ID);

        if ($edit) {
            $links[] = '<a href="'.esc_url($edit).'" target="_blank" rel="noopener">'.esc_html__('Edit', 'uams-mra').'</a>';
        }

        if ($links === []) {
            return $label;
        }

        return $label.' <span class="uams-mra-muted">('.implode(' &middot; ', $links).')</span>';
    }

    /**
     * Make one CSV cell safe to open in a spreadsheet.
     *
     * A cell that starts with = + - @ or a control character is read as a formula,
     * and a post title (which any author sets) ends up in this report.
     *
     * @param  string|int|float|null  $value  Cell text.
     */
    protected static function csv_cell($value): string
    {
        $value = (string) $value;

        return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'".$value : $value;
    }

    /**
     * Show that the offsite media could not be read, in place of the report.
     *
     * @param  UAMS_MRA_Offsite_Read_Exception|UAMS_MRA_Scan_Read_Exception  $failure  The failed read.
     */
    private function render_offsite_failure(UAMS_MRA_Offsite_Read_Exception|UAMS_MRA_Scan_Read_Exception $failure): void
    {
        ?>
		<div class="wrap uams-mra">
			<h1><?php esc_html_e('Offsite Media', 'uams-mra'); ?></h1>

			<div class="notice notice-error inline">
				<p>
					<?php esc_html_e('The offsite media report could not be shown because reading it from the database failed. Run the media scan again, or ask whoever maintains the site to check the database.', 'uams-mra'); ?>
				</p>
				<p><code><?php echo esc_html($failure->getMessage()); ?></code></p>
			</div>
		</div>
		<?php
    }

    /**
     * Stream the offsite report as CSV.
     *
     * The rows are read into a temporary stream first, so a read that fails ends in an error page rather than in a
     * download that stops part-way and looks complete.
     */
    public function export_offsite_csv(): void
    {
        if (! current_user_can(UAMS_MRA_CAP)) {
            wp_die(esc_html__('You do not have permission to export this report.', 'uams-mra'));
        }

        check_admin_referer('uams_mra_offsite_export');

        // The host is text.
        /** @var array{host?: string} $_GET */
        $host = isset($_GET['host']) ? sanitize_text_field(wp_unslash($_GET['host'])) : '';

        /** @var resource $out */
        $out = fopen('php://temp', 'w+');

        fputcsv(
            $out,
            ['file', 'url', 'host', 'occurrences', 'source_types', 'local_attachment_ids', 'stored_in'],
            ',',
            '"',
            ''
        );

        $offset = 0;

        try {
            do {
                $files = UAMS_MRA_Store::offsite_files($host, 200, $offset);

                foreach ($files as $file) {
                    $labels = [];
                    foreach (UAMS_MRA_Store::offsite_sources($file['url_hash'], 50) as $source) {
                        $labels[] = $source['source_type'].' #'.$source['source_id'].' '.$source['source_label'];
                    }

                    fputcsv(
                        $out,
                        [
                            self::csv_cell($file['base_norm']),
                            self::csv_cell($file['url']),
                            self::csv_cell($file['host']),
                            $file['hits'],
                            $file['source_types'],
                            // fputcsv() writes the stored text as it is, so the cast changes nothing.
                            // @pest-mutate-ignore:RemoveStringCast
                            (string) $file['local_ids'],
                            self::csv_cell(implode(' | ', $labels)),
                        ],
                        ',',
                        '"',
                        ''
                    );
                }

                $offset += 200;
            } while (count($files) === 200);
        } catch (UAMS_MRA_Offsite_Read_Exception $uAMSMRAOffsiteReadException) {
            wp_die(esc_html($uAMSMRAOffsiteReadException->getMessage()), '', ['response' => 500, 'back_link' => true]);
        }

        $this->send_csv_headers(self::csv_filename('offsite-', ''));

        rewind($out);
        fpassthru($out);

        // PHP closes the stream at exit, so closing it first changes nothing.
        // PHP closes the stream at exit, so no test can see this call go missing.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fclose($out);
        exit;
    }
}
