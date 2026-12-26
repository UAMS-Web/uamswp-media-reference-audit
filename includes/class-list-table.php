<?php

/**
 * Results table.
 */
defined('ABSPATH') || exit;

if (! class_exists('WP_List_Table')) {
    require_once ABSPATH.'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders scan results with filters and bulk delete.
 */
class UAMS_MRA_List_Table extends WP_List_Table
{
    /**
     * Counts used for the view links.
     *
     * @var array<string, int>
     */
    protected $summary = [];

    /**
     * Constructor.
     */
    public function __construct()
    {
        parent::__construct(
            [
                'singular' => 'media_item',
                'plural' => 'media_items',
                'ajax' => false,
            ]
        );

        $this->summary = UAMS_MRA_Store::summary();
    }

    /**
     * Current filter.
     *
     * @return string
     */
    public static function current_view()
    {
        $allowed = ['all', 'orphaned', 'unreferenced', 'unattached', 'weak', 'referenced'];

        // The request holds its values as text.
        /** @var array<string, string> $_REQUEST */
        // An absent name is not a view either, so it takes the same default as an unknown one.
        // A different fallback string would not be in the list, so it reads the same.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $view = isset($_REQUEST['view']) ? sanitize_key(wp_unslash($_REQUEST['view'])) : '';

        return in_array($view, $allowed, true) ? $view : self::default_view();
    }

    /**
     * Which view to open on when the URL does not name one.
     *
     * The first view with something in it, in order of how much it wants
     * attention. Landing on a fixed view means a site where that one happens to
     * be empty opens on a blank table and three zeroed tier cards, which reads
     * as a broken scan rather than a clean one -- and the counts underneath are
     * scoped to the view, so they zero out with it.
     *
     * @return string View key.
     */
    public static function default_view(): string
    {
        $s = UAMS_MRA_Store::summary();

        // No scan yet. Keep the original landing so the empty state still tells
        // people to run one.
        if (empty($s['total'])) {
            return 'orphaned';
        }

        $candidates = [
            'orphaned' => 'orphaned',
            'unreferenced' => 'unreferenced',
            'unattached' => 'unattached',
            'weak' => 'weak_only',
        ];

        foreach ($candidates as $view => $key) {
            // A missing count and a count of -1 are both "nothing", so the default only has to be below one.
            // @pest-mutate-ignore:DecrementInteger
            $count = $s[$key] ?? 0;

            if ($count > 0) {
                return $view;
            }
        }

        // Nothing needs attention. Show the library rather than an empty filter.
        return 'all';
    }

    /**
     * WHERE fragment for the current filter.
     *
     * @return string
     */
    protected function view_where()
    {
        return self::where_for_view(self::current_view());
    }

    /**
     * WHERE fragment for one view.
     *
     * Public and static so the triage cards can count inside the view being
     * looked at, rather than reporting on the whole library.
     *
     * @param  string  $view  View key.
     */
    public static function where_for_view($view): string
    {
        return match ($view) {
            'orphaned' => 'ref_count = 0 AND is_attached = 0',
            'unreferenced' => 'ref_count = 0',
            'unattached' => 'is_attached = 0',
            'weak' => 'ref_count > 0 AND ref_count_strict = 0',
            'referenced' => 'ref_count > 0',
            default => '1=1',
        };
    }

    /**
     * View links.
     *
     * @return array<string, string>
     */
    protected function get_views(): array
    {
        $s = $this->summary;
        $current = static::current_view();

        $views = [
            'orphaned' => [__('Unattached and unreferenced', 'uams-mra'), $s['orphaned'] ?? 0],
            'unreferenced' => [__('Not referenced anywhere', 'uams-mra'), $s['unreferenced'] ?? 0],
            'unattached' => [__('Not attached to a post', 'uams-mra'), $s['unattached'] ?? 0],
            'weak' => [__('Referenced by ID only', 'uams-mra'), $s['weak_only'] ?? 0],
            'referenced' => [__('In use', 'uams-mra'), ($s['total'] ?? 0) - ($s['unreferenced'] ?? 0)],
            'all' => [__('All media', 'uams-mra'), $s['total'] ?? 0],
        ];

        // Built from the registered menu rather than a second copy of the slug, so
        // this cannot drift from UAMS_MRA_Admin::SLUG again. menu_page_url() also
        // resolves against the current site, which matters on multisite.
        $base = menu_page_url(UAMS_MRA_Admin::SLUG, false);

        if (! $base) {
            $base = add_query_arg('page', UAMS_MRA_Admin::SLUG, admin_url('upload.php'));
        }

        $out = [];

        foreach ($views as $key => $view) {
            $url = add_query_arg('view', $key, $base);

            $out[$key] = sprintf(
                '<a href="%s"%s>%s <span class="count">(%s)</span></a>',
                esc_url($url),
                $current === $key ? ' class="current" aria-current="page"' : '',
                esc_html($view[0]),
                esc_html(number_format_i18n($view[1]))
            );
        }

        return $out;
    }

    /**
     * Columns.
     *
     * @return array<string, string>
     */
    public function get_columns(): array
    {
        return [
            'cb' => '<input type="checkbox" />',
            'thumb' => __('Preview', 'uams-mra'),
            'title' => __('File', 'uams-mra'),
            'status' => __('Status', 'uams-mra'),
            'triage' => __('Decision', 'uams-mra'),
            'attached' => __('Attached to', 'uams-mra'),
            'refs' => __('Referenced in', 'uams-mra'),
            'bytes' => __('Disk space', 'uams-mra'),
            'date' => __('Uploaded', 'uams-mra'),
        ];
    }

    /**
     * Sortable columns.
     *
     * @return array<string, array{string, bool}>
     */
    public function get_sortable_columns(): array
    {
        return [
            'title' => ['title', false],
            'bytes' => ['bytes', true],
            'date' => ['post_date', true],
        ];
    }

    /**
     * Bulk actions.
     *
     * @return array<string, string>
     */
    public function get_bulk_actions(): array
    {
        return [
            'uams_mra_delete' => __('Delete permanently', 'uams-mra'),
        ];
    }

    /**
     * Load rows.
     *
     * @return array{where: string, params: list<string>}
     */
    public static function build_query(): array
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $where = self::where_for_view(self::current_view());
        $params = [];

        // The request holds its values as text.
        /** @var array<string, string> $_REQUEST */
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $search = isset($_REQUEST['s']) ? trim(sanitize_text_field(wp_unslash($_REQUEST['s']))) : '';
        if ($search !== '') {
            $where .= ' AND (title LIKE %s OR file LIKE %s)';
            $like = '%'.$wpdb->esc_like($search).'%';
            $params[] = $like;
            $params[] = $like;
        }

        $tier = self::current_tier();
        if ($tier !== '') {
            $where .= ' AND ( '.UAMS_MRA_Triage::tier_where($tier).' )';
        }

        $disposition = self::current_disposition();
        if ($disposition !== '') {
            $where .= ' AND ( '.UAMS_MRA_Triage::disposition_where($disposition).' )';
        }

        return [
            'where' => $where,
            'params' => $params,
        ];
    }

    /**
     * Load rows.
     */
    public function prepare_items(): void
    {
        global $wpdb;
        /** @var wpdb $wpdb */
        $per_page = 50;
        $paged = max(1, $this->get_pagenum());
        $offset = ($paged - 1) * $per_page;
        $table = UAMS_MRA_Store::results_table();

        $query = self::build_query();
        /** @var literal-string $where */
        $where = $query['where'];
        $params = $query['params'];

        // 'bytes' is the fallback below, so it needs no entry of its own.
        $orderby_allowed = ['title', 'post_date', 'attachment_id'];
        // The request holds its values as text.
        /** @var array<string, string> $_REQUEST */
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $orderby = isset($_REQUEST['orderby']) ? sanitize_key(wp_unslash($_REQUEST['orderby'])) : 'bytes';
        /** @var literal-string $orderby */
        $orderby = in_array($orderby, $orderby_allowed, true) ? $orderby : 'bytes';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $order = isset($_REQUEST['order']) && sanitize_key(wp_unslash($_REQUEST['order'])) === 'asc' ? 'ASC' : 'DESC';

        $count_sql = "SELECT COUNT(*) FROM %i WHERE {$where}";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, $table, ...$params));

        $sql = "SELECT * FROM %i WHERE {$where} ORDER BY {$orderby} {$order}, attachment_id DESC LIMIT %d OFFSET %d";
        $sql_args = array_merge([$table], $params, [$per_page, $offset]);
        /** @var list<array<string, string>> $items */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $items = $wpdb->get_results($wpdb->prepare($sql, ...$sql_args), ARRAY_A);
        $this->items = $items;

        $this->set_pagination_args(
            [
                'total_items' => $total,
                'per_page' => $per_page,
                'total_pages' => (int) ceil($total / $per_page),
            ]
        );

        // These IDs never pass through WP_Query, so nothing has primed their meta.
        // Without this the Decision column costs two queries a row.
        if ($this->items) {
            /** @var array<int> $attachment_ids */
            $attachment_ids = wp_list_pluck($this->items, 'attachment_id');
            update_meta_cache('post', $attachment_ids);
        }

        $this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns(), 'title'];
    }

    /**
     * Tier currently filtered to, or '' for every tier.
     *
     * @return string
     */
    public static function current_tier()
    {
        // The request holds its values as text.
        /** @var array<string, string> $_REQUEST */
        // A different fallback string is not a tier, so it reads as no tier.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $tier = isset($_REQUEST['tier']) ? sanitize_key(wp_unslash($_REQUEST['tier'])) : '';

        return array_key_exists($tier, UAMS_MRA_Triage::tiers()) ? $tier : '';
    }

    /**
     * Disposition currently filtered to, or '' for any.
     *
     * @return string
     */
    public static function current_disposition()
    {
        // The request holds its values as text.
        /** @var array<string, string> $_REQUEST */
        // A different fallback string is not a disposition, so it reads as any.
        // @pest-mutate-ignore:EmptyStringToNotEmpty
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $value = isset($_REQUEST['disp']) ? sanitize_key(wp_unslash($_REQUEST['disp'])) : '';

        if ($value === 'none') {
            return 'none';
        }

        return array_key_exists($value, UAMS_MRA_Triage::dispositions()) ? $value : '';
    }

    /**
     * Checkbox column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     */
    public function column_cb($item): string
    {
        // `%d` reads the number out of a string itself, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveIntegerCast
        return sprintf('<input type="checkbox" name="ids[]" value="%d" />', (int) $item['attachment_id']);
    }

    /**
     * Thumbnail column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     * @return string
     */
    public function column_thumb($item)
    {
        $id = (int) $item['attachment_id'];

        if (wp_attachment_is_image($id)) {
            $image = wp_get_attachment_image($id, [60, 60], true, ['alt' => '']);
            if ($image) {
                return $image;
            }
        }

        return '<span class="dashicons dashicons-media-default" aria-hidden="true"></span>';
    }

    /**
     * File column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     */
    public function column_title($item): string
    {
        $id = (int) $item['attachment_id'];
        $title = $item['title'] !== '' ? $item['title'] : __('(no title)', 'uams-mra');

        // get_edit_post_link() returns null for an ID it cannot edit, and esc_url() reads null as the empty string, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        $out = '<strong><a href="'.esc_url((string) get_edit_post_link($id)).'">'.esc_html($title).'</a></strong>';
        $out .= '<div class="uams-mra-file">'.esc_html($item['file']).'</div>';
        $out .= '<div class="uams-mra-meta">ID '.$id.' &middot; '.esc_html($item['mime']).'</div>';

        // Equivalent: esc_url() reads false and null as the empty string, so the casts change nothing.
        $actions = [
            // owner: @joshdaugherty, review: 2027-01-26
            // @pest-mutate-ignore:RemoveStringCast
            'edit' => '<a href="'.esc_url((string) get_edit_post_link($id)).'">'.esc_html__('Edit', 'uams-mra').'</a>',
            // owner: @joshdaugherty, review: 2027-01-26
            // @pest-mutate-ignore:RemoveStringCast
            'view' => '<a href="'.esc_url((string) wp_get_attachment_url($id)).'" target="_blank" rel="noopener">'.esc_html__('Open file', 'uams-mra').'</a>',
        ];

        return $out.$this->row_actions($actions);
    }

    /**
     * Status column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     */
    public function column_status($item): string
    {
        $badges = [];

        if (! (int) $item['is_attached']) {
            $badges[] = '<span class="uams-mra-badge uams-mra-badge-warn">'.esc_html__('Unattached', 'uams-mra').'</span>';
        }

        if ((int) $item['ref_count'] === 0) {
            $badges[] = '<span class="uams-mra-badge uams-mra-badge-danger">'.esc_html__('No references', 'uams-mra').'</span>';
        } elseif ((int) $item['ref_count_strict'] === 0) {
            $badges[] = '<span class="uams-mra-badge uams-mra-badge-info">'.esc_html__('ID reference only', 'uams-mra').'</span>';
        } else {
            $badges[] = '<span class="uams-mra-badge uams-mra-badge-ok">'.esc_html__('In use', 'uams-mra').'</span>';
        }

        if ($item['parent_status'] === 'missing') {
            $badges[] = '<span class="uams-mra-badge uams-mra-badge-warn">'.esc_html__('Parent deleted', 'uams-mra').'</span>';
        } elseif ($item['parent_status'] === 'trash') {
            $badges[] = '<span class="uams-mra-badge uams-mra-badge-warn">'.esc_html__('Parent in trash', 'uams-mra').'</span>';
        }

        $render = $this->render_badge($item);
        if ($render !== '') {
            $badges[] = $render;
        }

        return implode(' ', $badges);
    }

    /**
     * Badge describing what happened when the parent page was opened.
     *
     * The three failure states are kept distinct on purpose. "Not on the page"
     * is evidence; "page unreachable" and "not checked" are the absence of it,
     * and must never look like the same thing on screen.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     */
    protected function render_badge($item): string
    {
        // A state that is not a string, or a different fallback string, is not a key of the map, so it
        // returns empty below like any other unknown state.
        // @pest-mutate-ignore:RemoveStringCast,EmptyStringToNotEmpty
        $state = isset($item['render_state']) ? (string) $item['render_state'] : '';

        $map = [
            'found' => ['ok', __('Shown on the page', 'uams-mra')],
            'offsite' => ['info', __('Same name served elsewhere', 'uams-mra')],
            'absent' => ['danger', __('Not on the page', 'uams-mra')],
            'error' => ['warn', __('Page unreachable', 'uams-mra')],
            'skipped' => ['warn', __('Page not checked', 'uams-mra')],
        ];

        if (! isset($map[$state])) {
            return '';
        }

        [$class, $label] = $map[$state];

        // The value is a database string; the test below reads it the same cast or not.
        // @pest-mutate-ignore:RemoveStringCast
        $checked = isset($item['render_checked_at']) ? (string) $item['render_checked_at'] : '';
        $title = ($checked && $checked !== '0000-00-00 00:00:00')
            /* translators: %s: date and time the parent page was read. */
            ? sprintf(__('Page read %s', 'uams-mra'), $checked)
            : '';

        // The note is only compared with '' and printed, which read a database string the same cast or not.
        // @pest-mutate-ignore:RemoveStringCast
        $note = isset($item['render_note']) ? (string) $item['render_note'] : '';
        if ($note !== '') {
            $title = $note.($title ? ' -- '.$title : '');
        }

        $badge = '<span class="uams-mra-badge uams-mra-badge-'.esc_attr($class).'"'
            .($title ? ' title="'.esc_attr($title).'"' : '').'>'
            .esc_html($label).'</span>';

        // The URL is only tested for truthiness and escaped, which read a database string the same cast or not.
        // @pest-mutate-ignore:RemoveStringCast
        $url = isset($item['render_url']) ? (string) $item['render_url'] : '';

        if ($url && in_array($state, ['absent', 'found', 'offsite'], true)) {
            $badge = '<a href="'.esc_url($url).'" target="_blank" rel="noopener">'.$badge.'</a>';
        }

        return $badge;
    }

    /**
     * Attached to column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     * @return string
     */
    public function column_attached($item)
    {
        $parent = (int) $item['parent_id'];

        if (! $parent) {
            return '<span class="uams-mra-muted">'.esc_html__('Nothing', 'uams-mra').'</span>';
        }

        $title = get_the_title($parent);
        $link = get_edit_post_link($parent);

        if (! $link) {
            /* translators: %d: post ID. */
            return esc_html(sprintf(__('Post %d (deleted)', 'uams-mra'), $parent));
        }

        return '<a href="'.esc_url($link).'">'.esc_html($title ?: '#'.$parent).'</a>';
    }

    /**
     * References column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     */
    public function column_refs($item): string
    {
        $count = (int) $item['ref_count'];

        if (! $count) {
            return '<span class="uams-mra-muted">'.esc_html__('None found', 'uams-mra').'</span>';
        }

        /** @var array<int, object{source_type: string, source_id: string, source_label: string, confidence: string, site_id: string}> $refs */
        $refs = UAMS_MRA_Store::get_refs((int) $item['attachment_id'], 5);
        $list = [];

        foreach ($refs as $ref) {
            $label = $ref->source_label;
            $link = in_array($ref->source_type, ['content', 'postmeta', 'revision', 'revision_meta'], true)
                ? get_edit_post_link((int) $ref->source_id)
                : '';

            // A numeric string compares with 2 as its number, so the cast changes nothing.
            // @pest-mutate-ignore:RemoveIntegerCast
            $weak = ((int) $ref->confidence < 2) ? ' <span class="uams-mra-muted">(by ID)</span>' : '';

            $list[] = $link
                ? '<li><a href="'.esc_url($link).'">'.esc_html($label).'</a>'.$weak.'</li>'
                : '<li>'.esc_html($label).$weak.'</li>';
        }

        $out = '<ul class="uams-mra-refs">'.implode('', $list).'</ul>';

        if ($count > count($refs)) {
            /* translators: %s: number of additional references. */
            $out .= '<span class="uams-mra-muted">'.esc_html(sprintf(__('and %s more', 'uams-mra'), number_format_i18n($count - count($refs)))).'</span>';
        }

        return $out;
    }

    /**
     * Disk space column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     * @return string
     */
    public function column_bytes($item)
    {
        $bytes = (int) $item['bytes'];

        // Equivalent: esc_html() reads false as the empty string, and size_format() returns false only for a negative size, which the cast above cannot produce.
        // @pest-mutate-ignore:RemoveStringCast
        return $bytes ? esc_html((string) size_format($bytes, 1)) : '<span class="uams-mra-muted">'.esc_html__('File missing', 'uams-mra').'</span>';
    }

    /**
     * Date column.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     * @return string
     */
    public function column_date($item)
    {
        // The option is a date format, which is text.
        /** @var string $format */
        $format = get_option('date_format');

        // Equivalent: esc_html() reads false as the empty string, so the cast changes nothing.
        // @pest-mutate-ignore:RemoveStringCast
        return esc_html((string) mysql2date($format, $item['post_date']));
    }

    /**
     * Empty state.
     */
    public function no_items(): void
    {
        esc_html_e('No media matches this filter. Run a scan if you have not yet, or pick another filter above.', 'uams-mra');
    }

    /**
     * Decision column: the tier the scan derived, and the mark a person set.
     *
     * @param  array  $item  Row.
     * @param  array<string, string>  $item
     */
    public function column_triage($item): string
    {
        $id = (int) $item['attachment_id'];
        $tier = UAMS_MRA_Triage::tier($item);
        $tiers = UAMS_MRA_Triage::tiers();
        $mark = UAMS_MRA_Triage::get($id);

        $out = '<div class="uams-mra-tri" data-id="'.$id.'" data-tier="'.esc_attr($tier).'"'
            .' data-d="'.esc_attr($mark['d']).'">';

        $out .= '<span class="uams-mra-tier uams-mra-tier-'.esc_attr($tier).'" title="'
            .esc_attr($tiers[$tier]['desc']).'">'
            .esc_html($tiers[$tier]['label']).'</span>';

        $out .= '<span class="uams-mra-tri-buttons">';
        foreach (UAMS_MRA_Triage::dispositions() as $key => $label) {
            $on = ($mark['d'] === $key);
            $out .= '<button type="button" class="uams-mra-tri-btn" data-d="'.esc_attr($key).'"'
                .' aria-pressed="'.($on ? 'true' : 'false').'">'
                .esc_html($label).'</button>';
        }

        $out .= '</span>';

        $out .= '<input type="text" class="uams-mra-tri-note" value="'.esc_attr($mark['n']).'"'
            .' maxlength="'.UAMS_MRA_Triage::NOTE_MAX.'"'
            .' placeholder="'.esc_attr__('Note, or who to ask…', 'uams-mra').'"'
            .' aria-label="'.esc_attr__('Note about this file', 'uams-mra').'"'
            .(($mark['d'] || $mark['n']) ? '' : ' hidden').' />';

        $out .= '<span class="uams-mra-tri-state" aria-live="polite"></span>';
        $out .= '</div>';

        return $out;
    }
}
