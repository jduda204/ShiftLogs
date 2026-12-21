<?php
/**
 * Administration Panel (ported from admin_control.php).
 *
 * Shown in wp-admin under "Shift Logbook", and optionally on a page with [ccdf_logbook_admin]
 * (useful when logbook Admins are kept out of wp-admin by another plugin).
 *
 * Access: WordPress Administrators get every section; logbook "Admin" users get Users, Quick
 * Actions, Log Search and Audit Log. Every change, export and blocked attempt is audited.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Admin
{
    const PAGE_SIZE  = 100;
    const EXPORT_MAX = 20000;
    const SECTIONS   = array('shifts', 'users', 'posts', 'postcats', 'logcats', 'quick', 'logs', 'audit', 'backups', 'appearance', 'settings');
    const LOG_FILTER_KEYS   = array('lf_from', 'lf_to', 'lf_shift', 'lf_unit', 'lf_cat', 'lf_user', 'lf_q', 'lf_status', 'lp');
    const AUDIT_FILTER_KEYS = array('af_from', 'af_to', 'af_admin', 'af_action', 'af_type', 'ap');

    /** entity => table / section / name column / audit type */
    const ENTITIES = array(
        'shift'   => array('table' => 'shift_cards',     'section' => 'shifts',   'name' => 'name',          'audit' => 'shift_card'),
        'user'    => array('table' => 'users',           'section' => 'users',    'name' => 'display_name',  'audit' => 'user'),
        'post'    => array('table' => 'post',            'section' => 'posts',    'name' => 'unit_name',     'audit' => 'post'),
        'postcat' => array('table' => 'post_categories', 'section' => 'postcats', 'name' => 'category_name', 'audit' => 'post_category'),
        'logcat'  => array('table' => 'log_categories',  'section' => 'logcats',  'name' => 'category_name', 'audit' => 'log_category'),
        'quick'   => array('table' => 'quick_actions',   'section' => 'quick',    'name' => 'button_label',  'audit' => 'quick_action'),
        'log'     => array('table' => 'unit_logs',       'section' => 'logs',     'name' => 'unit',          'audit' => 'log_entry'),
    );

    private static $base_url = '';
    private static $sync_skipped = array();

    public static function init()
    {
        add_action('admin_menu', array(__CLASS__, 'menu'));
        add_action('admin_init', array(__CLASS__, 'admin_init'));
    }

    public static function menu()
    {
        $hook = add_menu_page(
            __('CCDF Shift Logbook', 'ccdf-logbook'),
            __('Shift Logbook', 'ccdf-logbook'),
            CCDF_Auth::CAP,
            'ccdf-logbook',
            array(__CLASS__, 'wp_admin_page'),
            'dashicons-book-alt',
            26
        );
        add_action('load-' . $hook, function () {
            CCDF_Frontend::register_assets();
            CCDF_Frontend::enqueue_base();
        });
    }

    /** wp-admin: process POSTs / exports before any output. */
    public static function admin_init()
    {
        if (!isset($_GET['page']) || $_GET['page'] !== 'ccdf-logbook') {
            return;
        }
        self::set_base_url(admin_url('admin.php?page=ccdf-logbook'));
        if (!current_user_can(CCDF_Auth::CAP)) {
            return;   // WordPress itself shows "not allowed"
        }
        self::handle_request();
    }

    public static function wp_admin_page()
    {
        self::set_base_url(admin_url('admin.php?page=ccdf-logbook'));
        echo self::render(true); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in template
    }

    // ------------------------------------------------------------------ URLs, access
    public static function set_base_url($url)
    {
        self::$base_url = $url;
    }

    /** Panel URL with query args (section "s", messages, filters ...). */
    public static function url($args = array())
    {
        $base = self::$base_url ?: admin_url('admin.php?page=ccdf-logbook');
        $base = remove_query_arg(array_merge(array('ccdf_s', 'ccdf_m', 'ccdf_e', 'ccdf_export', '_ccdfnonce', 'ccdf_file'), self::LOG_FILTER_KEYS, self::AUDIT_FILTER_KEYS), $base);
        return add_query_arg(array_map('rawurlencode', array_filter($args, function ($v) { return $v !== null && $v !== ''; })), $base);
    }

    /**
     * Settings sections added by add-on modules (filter ccdf_admin_sections):
     *   key => array(
     *     'label'    => 'Booking Intake',          // left-menu text
     *     'render'   => callable(),                 // echoes the section's HTML (use CCDF_Admin::hidden() in forms)
     *     'save'     => callable(),                 // handles its POST; returns true, or an error message
     *     'lb_admin' => false,                      // also open to logbook Admins (default: WordPress Administrators only)
     *   )
     */
    public static function addon_sections()
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = array();
        foreach ((array) apply_filters('ccdf_admin_sections', array()) as $key => $a) {
            $key = sanitize_key($key);
            if ($key === '' || in_array($key, self::SECTIONS, true) || isset(self::ENTITIES[$key]) || !is_array($a) || empty($a['render'])) {
                continue;
            }
            $cache[$key] = wp_parse_args($a, array('label' => $key, 'save' => null, 'lb_admin' => false));
        }
        return $cache;
    }

    /** Built-in sections plus add-on sections (add-ons go just before Appearance). */
    public static function all_sections()
    {
        $out = array();
        foreach (self::SECTIONS as $s) {
            if ($s === 'appearance') {
                $out = array_merge($out, array_keys(self::addon_sections()));
            }
            $out[] = $s;
        }
        return $out;
    }

    public static function allowed_sections()
    {
        $c = CCDF_Auth::ctx();
        // Site administrators and logbook Admins (Super Users) have every section.
        if ($c['is_admin'] || $c['can_panel']) {
            return self::all_sections();
        }
        return array();
    }

    public static function can($section)
    {
        return in_array($section, self::allowed_sections(), true);
    }

    public static function audit_denied()
    {
        $c = CCDF_Auth::ctx();
        ccdf_audit('admin_access_denied', 'admin_panel', null, array(
            'request_uri'  => substr((string) ($_SERVER['REQUEST_URI'] ?? ''), 0, 300),
            'method'       => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            'wp_roles'     => array_values((array) wp_get_current_user()->roles),
            'logbook_role' => $c['role'] ?? null,
        ));
    }

    private static function section_denied($what, $json = false)
    {
        ccdf_audit('admin_section_denied', 'admin_panel', null, array(
            'what'        => $what,
            'request_uri' => substr((string) ($_SERVER['REQUEST_URI'] ?? ''), 0, 300),
            'method'      => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
        ));
        if ($json) {
            return CCDF_REST::err(__('You do not have access to this section.', 'ccdf-logbook'), 403);
        }
        wp_die(esc_html__('Access Denied: your role does not include this section of the Administration Panel.', 'ccdf-logbook'), '', array('response' => 403, 'back_link' => true));
    }

    /** A logbook Admin must not change (e.g. lock out) a WordPress Administrator. */
    private static function protected_target($email)
    {
        if (CCDF_Auth::ctx()['is_admin']) {
            return false;
        }
        $wpu = get_user_by('email', $email);
        return $wpu && in_array('administrator', (array) $wpu->roles, true);
    }

    // ------------------------------------------------------------------ messages
    public static function ok_msgs()
    {
        return array(
            'added'       => 'Added.',
            'updated'     => 'Saved.',
            'deleted'     => 'Deleted.',
            'activated'   => 'Activated.',
            'deactivated' => 'Deactivated. Existing log entries are not affected.',
            'voided'      => 'Entry voided. It remains on the record, struck through.',
            'restored'    => 'Entry restored.',
            'appearance'  => 'Appearance saved.',
            'settings'    => 'Settings saved.',
            'renamed'     => 'Post renamed. Its existing log entries now show the new name. Officers using this post will need to select it again in Active Shift Setup.',
            'shown'       => 'Category is now visible to officers.',
            'hidden'      => 'Category is now hidden from officers (supervisors still see it; quick actions using it still work).',
            'approved'    => 'Account approved. It can now view the Facility Overview only.',
            'revoked'     => 'Access removed. The account is awaiting approval again.',
            'backup_done'    => 'Backup created.',
            'backup_saved'   => 'Backup settings saved.',
            'backup_deleted' => 'Backup deleted.',
            'user_deleted'   => 'Account deleted from the website and the logbook. Past log entries still show the person\'s name.',
            'rank_defaults'  => 'Default access by rank saved. It is given to each new account when it enrolls.',
            'rank_applied'   => 'Default access by rank saved and applied to existing accounts.',
        );
    }

    public static function err_msgs()
    {
        return array(
            'nonce'          => 'Security check failed. Reload the page and try again.',
            'required'       => 'Please fill in all required fields.',
            'toolong'        => 'One of the values is too long.',
            'time'           => 'Start and end times must be valid (HH:MM).',
            'duplicate'      => 'That name already exists.',
            'notfound'       => 'Record not found.',
            'badref'         => 'The selected category does not exist.',
            'inuse'          => 'This item is in use and cannot be deleted. Deactivate it instead.',
            'locked'         => 'This item is locked because the logbook depends on it (Routine, LATE ENTRY, PREA ROUNDS and RHU cannot be renamed, deactivated or deleted, and Routine cannot be hidden).',
            'lastactive'     => 'At least one shift card must remain active.',
            'selfdeactivate' => 'You cannot deactivate your own logbook account.',
            'badrole'        => 'Invalid role.',
            'badrank'        => 'That rank is not one of the choices set up in the profile field rank_field (User Registration & Membership).',
            'wpmanaged'      => 'Users come from website registration. Change their logbook role or deactivate them here; add accounts on the website.',
            'db'             => 'Database error. Nothing was changed.',
            'badaction'      => 'Unknown action.',
            'reason'         => 'Please enter a reason of at least 5 characters.',
            'alreadyvoided'  => 'That entry is already voided.',
            'noadminrole'    => 'Only a site administrator can give the logbook role "Admin".',
            'protected'      => 'Only a site administrator can change the logbook account of a site administrator.',
            'baddomain'      => 'Enter an email domain such as @example.com.',
            'bademail'       => 'Enter a valid email address, or leave it blank.',
            'backup_failed'  => 'The backup failed. See "Last backup" below for the reason.',
            'nodelete'       => 'Only a site administrator can delete accounts.',
            'selfdelete'     => 'You cannot delete your own account.',
            'deleteadmin'    => 'Site administrator accounts cannot be deleted here.',
            'helpurl'        => 'Help document: enter a link that starts with https:// (or http://).',
            'helpnone'       => 'Help document: upload a PDF or choose one from the list.',
            'helpupload'     => 'Your account is not allowed to upload files. Choose a file already in the Media Library, or use a link.',
            'helpfile'       => 'The Help document could not be uploaded (it must be a PDF).',
        );
    }

    // ------------------------------------------------------------------ request helpers
    private static function p_str($key)
    {
        $v = $_POST[$key] ?? '';
        return is_string($v) ? sanitize_text_field(wp_unslash($v)) : '';
    }

    private static function p_text($key)
    {
        $v = $_POST[$key] ?? '';
        if (!is_string($v)) {
            return '';
        }
        $v = wp_check_invalid_utf8(wp_unslash($v));
        return trim(str_replace(array("\0", "\r\n", "\r"), array('', "\n", "\n"), $v));
    }

    private static function p_int($key)
    {
        return (int) ($_POST[$key] ?? 0);
    }

    public static function g($key)
    {
        return (isset($_GET[$key]) && is_string($_GET[$key])) ? trim(sanitize_text_field(wp_unslash($_GET[$key]))) : '';
    }

    /** Filter keys from the current GET (or POST, for redirects back to the same view). */
    private static function filter_args($keys, $source)
    {
        $out = array();
        foreach ($keys as $k) {
            if (isset($source[$k]) && is_string($source[$k]) && $source[$k] !== '') {
                $out[$k] = sanitize_text_field(wp_unslash($source[$k]));
            }
        }
        return $out;
    }

    private static function go($entity_or_section, $kind, $code)
    {
        $section = isset(self::ENTITIES[$entity_or_section]) ? self::ENTITIES[$entity_or_section]['section'] : $entity_or_section;
        $args = array('ccdf_s' => $section, ($kind === 'e' ? 'ccdf_e' : 'ccdf_m') => $code);
        if ($section === 'logs') {
            $args += self::filter_args(self::LOG_FILTER_KEYS, $_POST);
        }
        wp_safe_redirect(self::url($args));
        exit;
    }

    private static function norm_time($t)
    {
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t)) {
            return null;
        }
        return strlen($t) === 5 ? $t . ':00' : $t;
    }

    private static function next_sort($table)
    {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT MAX(sort_order) FROM `' . CCDF_DB::t($table) . '`') + 1;
    }

    private static function prep($sql, $params)
    {
        global $wpdb;
        return $params ? $wpdb->prepare($sql, $params) : $sql;
    }

    /** Local calendar day (WordPress time zone) -> UTC datetime string for start/end of that day. */
    private static function day_to_utc($db_date, $end)
    {
        $dt = new DateTime($db_date . ($end ? ' 23:59:59' : ' 00:00:00'), wp_timezone());
        $dt->setTimezone(new DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------------ WHERE builders
    public static function log_where(&$error)
    {
        global $wpdb;
        $w = array('1=1');
        $p = array();
        $error = '';
        $df = ccdf_mdy_to_db(self::g('lf_from'));
        $dt = ccdf_mdy_to_db(self::g('lf_to'));
        if ($df === null || $dt === null) {
            $error = 'Enter valid dates.';
            $df = $dt = '';
        } elseif ($df !== '' && $dt !== '' && $dt < $df) {
            $error = 'The end date is before the start date.';
            $df = $dt = '';
        }
        if ($df !== '') { $w[] = 'l.log_date >= %s'; $p[] = $df; }
        if ($dt !== '') { $w[] = 'l.log_date <= %s'; $p[] = $dt; }
        self::$log_from_date = (string) $df;     // archived years are searched only when the range reaches them
        if ((int) self::g('lf_shift') > 0) { $w[] = 'l.shift_id = %d'; $p[] = (int) self::g('lf_shift'); }
        if (self::g('lf_unit') !== '')     { $w[] = 'l.unit = %s';     $p[] = self::g('lf_unit'); }
        if (self::g('lf_cat') !== '')      { $w[] = 'l.category = %s'; $p[] = self::g('lf_cat'); }
        if ((int) self::g('lf_user') > 0)  { $w[] = 'l.user_id = %d';  $p[] = (int) self::g('lf_user'); }
        if (self::g('lf_q') !== '')        { $w[] = 'l.details LIKE %s'; $p[] = '%' . $wpdb->esc_like(self::g('lf_q')) . '%'; }
        if (self::g('lf_status') === 'voided') { $w[] = 'l.is_voided = 1'; }
        if (self::g('lf_status') === 'active') { $w[] = 'l.is_voided = 0'; }
        return array(implode(' AND ', $w), $p);
    }

    public static function audit_where(&$error)
    {
        $w = array('1=1');
        $p = array();
        $error = '';
        $df = ccdf_mdy_to_db(self::g('af_from'));
        $dt = ccdf_mdy_to_db(self::g('af_to'));
        if ($df === null || $dt === null) {
            $error = 'Enter valid dates.';
            $df = $dt = '';
        } elseif ($df !== '' && $dt !== '' && $dt < $df) {
            $error = 'The end date is before the start date.';
            $df = $dt = '';
        }
        if ($df !== '') { $w[] = 'a.created_at >= %s'; $p[] = self::day_to_utc($df, false); }
        if ($dt !== '') { $w[] = 'a.created_at <= %s'; $p[] = self::day_to_utc($dt, true); }
        if ((int) self::g('af_admin') > 0) { $w[] = 'a.admin_user_id = %d'; $p[] = (int) self::g('af_admin'); }
        if (self::g('af_action') !== '')   { $w[] = 'a.action = %s';        $p[] = self::g('af_action'); }
        if (self::g('af_type') !== '')     { $w[] = 'a.target_type = %s';   $p[] = self::g('af_type'); }
        return array(implode(' AND ', $w), $p);
    }

    /** Start date of the current Log Search ('' = all dates). */
    private static $log_from_date = '';

    private static function log_from()
    {
        return 'FROM ' . ccdf_logs_source(self::$log_from_date) . ' l
            LEFT JOIN `' . CCDF_DB::t('shift_cards') . '` s ON s.id = l.shift_id
            LEFT JOIN `' . CCDF_DB::t('users') . '` u  ON u.id  = l.user_id
            LEFT JOIN `' . CCDF_DB::t('users') . '` vu ON vu.id = l.voided_by';
    }

    // ------------------------------------------------------------------ request router
    /** Handles POST actions and CSV exports. Exits when it handled something. */
    public static function handle_request()
    {
        $c = CCDF_Auth::ctx();
        // Viewing a section the user may not open: deny (and audit) before any output is sent.
        $want = self::g('ccdf_s');
        if ($c['can_panel'] && $want !== '' && in_array($want, self::all_sections(), true) && !self::can($want)) {
            self::section_denied('view ' . $want);
        }
        $is_post   = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ccdf_admin_post']);
        $is_export = isset($_GET['ccdf_export']) && is_string($_GET['ccdf_export']);
        if (!$is_post && !$is_export) {
            return;
        }
        if (!$c['can_panel']) {
            self::audit_denied();
            wp_die(esc_html__('Access Denied: the Administration Panel is limited to site administrators and logbook Admins.', 'ccdf-logbook'), '', array('response' => 403));
        }
        if ($is_export) {
            self::export(sanitize_key(wp_unslash($_GET['ccdf_export'])));
            return;
        }
        self::handle_post();
    }

    // ------------------------------------------------------------------ exports
    private static function csv_start($filename)
    {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo "\xEF\xBB\xBF";
        return fopen('php://output', 'w');
    }

    private static function export($which)
    {
        global $wpdb;
        if (!wp_verify_nonce(isset($_GET['_ccdfnonce']) ? sanitize_text_field(wp_unslash($_GET['_ccdfnonce'])) : '', 'ccdf_export')) {
            wp_die(esc_html__('Security check failed. Reload the page and try again.', 'ccdf-logbook'), '', array('response' => 403, 'back_link' => true));
        }
        if ($which === 'logs_csv') {
            if (!self::can('logs')) {
                self::section_denied('export logs_csv');
            }
            list($where, $params) = self::log_where($ferr);
            if ($ferr !== '') {
                wp_die(esc_html($ferr), '', array('response' => 422, 'back_link' => true));
            }
            $rows = $wpdb->get_results(self::prep(
                'SELECT l.id, l.log_date, s.name AS shift_card_name, l.shift AS shift_snapshot, l.unit, l.entry_time, l.category, l.details,
                        u.display_name, l.is_voided, l.void_reason, l.voided_at, vu.display_name AS voided_by_name ' . self::log_from() .
                " WHERE $where ORDER BY l.log_date ASC, l.entry_time ASC, l.id ASC LIMIT " . (self::EXPORT_MAX + 1), $params));
            if ($wpdb->last_error) {
                error_log('CCDF logs export failed: ' . $wpdb->last_error);
                wp_die(esc_html__('Database error.', 'ccdf-logbook'), '', array('response' => 500));
            }
            if (count($rows) > self::EXPORT_MAX) {
                wp_die(esc_html(sprintf('More than %s entries match. Narrow the filters and try again.', number_format(self::EXPORT_MAX))), '', array('response' => 422, 'back_link' => true));
            }
            ccdf_audit('logs_export', 'log_entry', null, array('rows' => count($rows), 'filters' => self::filter_args(self::LOG_FILTER_KEYS, $_GET)));
            $out = self::csv_start('log_search_' . gmdate('Ymd_His') . '.csv');
            fputcsv($out, array('ID', 'Date', 'Shift Card', 'Unit/Post', 'Time (HHMM)', 'Category', 'Details', 'Logged By', 'Status', 'Voided By', 'Voided At (UTC)', 'Void Reason'), ',', '"', '\\');
            foreach ($rows as $r) {
                fputcsv($out, array(
                    $r->id, ccdf_fmt_date($r->log_date), ccdf_csv_safe($r->shift_card_name ?: $r->shift_snapshot), ccdf_csv_safe($r->unit),
                    preg_match('/^\d{4}$/', $r->entry_time) ? '="' . $r->entry_time . '"' : ccdf_csv_safe($r->entry_time),
                    ccdf_csv_safe($r->category), ccdf_csv_safe($r->details), ccdf_csv_safe($r->display_name ?: 'System'),
                    (int) $r->is_voided ? 'VOIDED' : 'Active', ccdf_csv_safe($r->voided_by_name), $r->voided_at, ccdf_csv_safe($r->void_reason),
                ), ',', '"', '\\');
            }
            fclose($out);
            exit;
        }
        if ($which === 'audit_csv') {
            if (!self::can('audit')) {
                self::section_denied('export audit_csv');
            }
            list($where, $params) = self::audit_where($ferr);
            if ($ferr !== '') {
                wp_die(esc_html($ferr), '', array('response' => 422, 'back_link' => true));
            }
            $rows = $wpdb->get_results(self::prep(
                'SELECT a.id, a.created_at, u.display_name AS admin_name, a.action, a.target_type, a.target_id, a.details, a.ip_address
                   FROM `' . CCDF_DB::t('admin_audit_log') . '` a LEFT JOIN `' . CCDF_DB::t('users') . "` u ON u.id = a.admin_user_id
                  WHERE $where ORDER BY a.id DESC LIMIT " . (self::EXPORT_MAX + 1), $params));
            if ($wpdb->last_error) {
                error_log('CCDF audit export failed: ' . $wpdb->last_error);
                wp_die(esc_html__('Database error.', 'ccdf-logbook'), '', array('response' => 500));
            }
            if (count($rows) > self::EXPORT_MAX) {
                wp_die(esc_html(sprintf('More than %s entries match. Narrow the filters and try again.', number_format(self::EXPORT_MAX))), '', array('response' => 422, 'back_link' => true));
            }
            ccdf_audit('audit_export', 'audit_log', null, array('rows' => count($rows), 'filters' => self::filter_args(self::AUDIT_FILTER_KEYS, $_GET)));
            $out = self::csv_start('audit_log_' . gmdate('Ymd_His') . '.csv');
            fputcsv($out, array('ID', 'Time (facility time zone)', 'User', 'Action', 'Target Type', 'Target ID', 'IP Address', 'Details'), ',', '"', '\\');
            foreach ($rows as $r) {
                fputcsv($out, array(
                    $r->id, ccdf_local_time($r->created_at, 'm/d/Y H:i:s'), ccdf_csv_safe($r->admin_name ?: 'System'),
                    ccdf_csv_safe($r->action), ccdf_csv_safe($r->target_type), $r->target_id, $r->ip_address, ccdf_csv_safe($r->details),
                ), ',', '"', '\\');
            }
            fclose($out);
            exit;
        }
        if ($which === 'backup') {
            if (!self::can('backups')) {
                self::section_denied('download backup');
            }
            CCDF_Backup::send(isset($_GET['ccdf_file']) ? (string) wp_unslash($_GET['ccdf_file']) : '');
        }
        wp_die(esc_html__('Unknown export.', 'ccdf-logbook'), '', array('response' => 400));
    }

    // ------------------------------------------------------------------ reorder (REST)
    public static function rest_reorder(WP_REST_Request $req)
    {
        global $wpdb;
        $entity = $req->get_param('entity');
        if (!is_string($entity) || !isset(self::ENTITIES[$entity]) || $entity === 'user' || $entity === 'log') {
            return CCDF_REST::err(__('Invalid list.', 'ccdf-logbook'), 422);
        }
        if (!self::can(self::ENTITIES[$entity]['section'])) {
            return self::section_denied('reorder ' . $entity, true);
        }
        $ids = array();
        foreach ((array) $req->get_param('order') as $id) {
            if ((int) $id > 0) {
                $ids[] = (int) $id;
            }
        }
        if (!$ids) {
            return CCDF_REST::err(__('Nothing to reorder.', 'ccdf-logbook'), 422);
        }
        $table = CCDF_DB::t(self::ENTITIES[$entity]['table']);
        foreach ($ids as $index => $id) {
            if ($wpdb->update($table, array('sort_order' => min($index + 1, $entity === 'shift' ? 255 : PHP_INT_MAX)), array('id' => $id), array('%d'), array('%d')) === false) {
                error_log('CCDF reorder failed: ' . $wpdb->last_error);
                return CCDF_REST::err(__('Database error.', 'ccdf-logbook'), 500);
            }
        }
        ccdf_audit(self::ENTITIES[$entity]['audit'] . '_reorder', self::ENTITIES[$entity]['audit'], null, array('order' => $ids));
        return new WP_REST_Response(array('success' => true), 200);
    }

    // ------------------------------------------------------------------ POST actions
    private static function set_active($entity, $id, $active)
    {
        global $wpdb;
        $E  = self::ENTITIES[$entity];
        $t  = CCDF_DB::t($E['table']);
        $nc = $E['name'];
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, {$nc} AS nm, is_active FROM `{$t}` WHERE id = %d", $id));
        if (!$row) {
            self::go($entity, 'e', 'notfound');
        }
        if ($entity === 'user') {
            $email = (string) $wpdb->get_var($wpdb->prepare('SELECT email FROM `' . CCDF_DB::t('users') . '` WHERE id = %d', $id));
            if (self::protected_target($email)) {
                self::go($entity, 'e', 'protected');
            }
        }
        if (!$active) {
            if ($entity === 'logcat' && ccdf_category_lock_reason($row->nm) !== '') {
                self::go($entity, 'e', 'locked');
            }
            if ($entity === 'shift' && (int) $row->is_active === 1
                && (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$t}` WHERE is_active = 1") <= 1) {
                self::go($entity, 'e', 'lastactive');
            }
            if ($entity === 'user' && (int) $row->id === (int) CCDF_Auth::ctx()['id']) {
                self::go($entity, 'e', 'selfdeactivate');
            }
        }
        if ($wpdb->update($t, array('is_active' => $active ? 1 : 0), array('id' => $id), array('%d'), array('%d')) === false) {
            error_log('CCDF set_active failed: ' . $wpdb->last_error);
            self::go($entity, 'e', 'db');
        }
        ccdf_audit($E['audit'] . ($active ? '_activate' : '_deactivate'), $E['audit'], $id, array('name' => $row->nm));
        self::go($entity, 'm', $active ? 'activated' : 'deactivated');
    }

    private static function handle_post()
    {
        global $wpdb;
        $c      = CCDF_Auth::ctx();
        $entity = self::p_str('entity');
        $action = self::p_str('ccdf_action');
        $nonce_ok = wp_verify_nonce(isset($_POST['ccdf_nonce']) ? sanitize_text_field(wp_unslash($_POST['ccdf_nonce'])) : '', 'ccdf_admin');

        // ===================== ADD-ON MODULE SETTINGS (e.g. Booking Intake, RHU Roster) =====================
        $addons = self::addon_sections();
        if (isset($addons[$entity])) {
            if (!$nonce_ok) {
                self::go($entity, 'e', 'nonce');
            }
            if (!self::can($entity)) {
                self::section_denied('post ' . $entity);
            }
            $res = is_callable($addons[$entity]['save']) ? call_user_func($addons[$entity]['save']) : 'This section has nothing to save.';
            if ($res !== true) {
                set_transient('ccdf_addon_err_' . get_current_user_id(), (string) $res, 120);
                self::go($entity, 'e', 'addon');
            }
            self::go($entity, 'm', 'settings');
        }

        // ===================== BACKUPS (WordPress Administrators only) =====================
        if ($entity === 'backup') {
            if (!$nonce_ok) {
                self::go('backups', 'e', 'nonce');
            }
            if (!self::can('backups')) {
                self::section_denied('post backup ' . $action);
            }
            if ($action === 'run') {
                $r = CCDF_Backup::create('manual');
                self::go('backups', $r['ok'] ? 'm' : 'e', $r['ok'] ? 'backup_done' : 'backup_failed');
            }
            if ($action === 'delete') {
                $file = basename(self::p_str('file'));   // validated against the backup name pattern
                if (!CCDF_Backup::delete($file)) {
                    self::go('backups', 'e', 'notfound');
                }
                ccdf_audit('backup_deleted', 'backup', null, array('file' => $file));
                self::go('backups', 'm', 'backup_deleted');
            }
            if ($action === 'save') {
                $email = sanitize_email(self::p_str('backup_email'));
                if (self::p_str('backup_email') !== '' && !is_email($email)) {
                    self::go('backups', 'e', 'bademail');
                }
                $new = array(
                    'enabled' => self::p_int('backup_enabled') === 1 ? 1 : 0,
                    'hour'    => min(23, max(0, self::p_int('backup_hour'))),
                    'keep'    => min(365, max(1, self::p_int('backup_keep'))),
                    'email'   => $email,
                );
                $before = CCDF_Backup::opts();
                CCDF_Backup::save_opts($new);
                ccdf_audit('backup_settings_update', 'settings', null, array('before' => $before, 'after' => $new));
                self::go('backups', 'm', 'backup_saved');
            }
            if ($action === 'archive' || $action === 'unarchive') {
                $year = self::p_int('archive_year');
                $r    = ccdf_archive_move_year($year, $action === 'unarchive');
                if (is_wp_error($r)) {
                    set_transient('ccdf_addon_err_' . get_current_user_id(), $r->get_error_message(), 120);
                    self::go('backups', 'e', 'addon');
                }
                ccdf_audit($action === 'archive' ? 'log_year_archived' : 'log_year_unarchived', 'settings', null, array('year' => $year, 'entries' => (int) $r));
                set_transient('ccdf_archive_msg_' . get_current_user_id(), ($action === 'archive'
                    ? number_format((int) $r) . ' entries from ' . $year . ' moved to the archive. They are still found by Log Search and the Facility Overview.'
                    : number_format((int) $r) . ' entries from ' . $year . ' brought back into the daily log.'), 120);
                self::go('backups', 'm', 'archived');
            }
            self::go('backups', 'e', 'badaction');
        }

        // ===================== APPEARANCE / SETTINGS (WordPress Administrators only) =====================
        if ($entity === 'appearance' || $entity === 'settings') {
            if (!$nonce_ok) {
                self::go($entity, 'e', 'nonce');
            }
            if (!self::can($entity)) {
                self::section_denied('post ' . $entity);
            }
            if ($entity === 'settings' && in_array($action, array('upd_upload', 'upd_install', 'upd_cancel', 'upd_channel'), true)) {
                list($t, $msg) = CCDF_Plugin_Update::handle($action);
                if ($t === 'e') {
                    set_transient('ccdf_addon_err_' . get_current_user_id(), $msg, 120);
                    self::go('settings', 'e', 'addon');
                }
                set_transient('ccdf_archive_msg_' . get_current_user_id(), $msg, 120);
                self::go('settings', 'm', 'archived');
            }
            if ($entity === 'settings' && $action === 'check_updates') {
                if (!CCDF_Plugin_Update::can()) {
                    self::section_denied('post settings check_updates');
                }
                $r = CCDF_Updater::remote(true);
                delete_site_transient('update_plugins');   // the Plugins screen checks again
                $msg = is_wp_error($r) ? '⚠️ ' . $r->get_error_message()
                    : (version_compare((string) $r['version'], CCDF_VERSION, '>')
                        ? 'Version ' . $r['version'] . ' is available on the ' . CCDF_Updater::channel() . ' channel. Install it under Plugin update (this site has ' . CCDF_VERSION . ').'
                        : 'This site is up to date (' . CCDF_VERSION . '; the ' . CCDF_Updater::channel() . ' channel offers ' . $r['version'] . ').');
                set_transient('ccdf_archive_msg_' . get_current_user_id(), $msg, 120);
                self::go('settings', 'm', 'archived');
            }
            if ($entity === 'appearance') {
                $def   = self::p_str('theme_default');
                $acc   = self::p_str('theme_accent');
                $allow = self::p_str('theme_allow_user') === '1' ? '1' : '0';
                if (!in_array($def, array('light', 'dark', 'auto'), true) || !array_key_exists($acc, CCDF_Settings::accents())) {
                    self::go('appearance', 'e', 'required');
                }
                $before = array('default' => CCDF_Settings::theme_default(), 'allow_user' => CCDF_Settings::theme_allow_user() ? '1' : '0', 'accent' => CCDF_Settings::theme_accent(), 'tab_order' => CCDF_Settings::tab_order());
                $tabs   = array_values(array_unique(array_intersect(array_map(function ($v) { return sanitize_key(wp_unslash((string) $v)); }, (array) ($_POST['tab_order'] ?? array())), array_keys(CCDF_Settings::tab_labels()))));
                $ok = CCDF_Settings::set('theme_default', $def) && CCDF_Settings::set('theme_allow_user', $allow) && CCDF_Settings::set('theme_accent', $acc)
                    && ($tabs ? CCDF_Settings::set('tab_order', implode(',', $tabs)) : true);
                if (!$ok) {
                    self::go('appearance', 'e', 'db');
                }
                ccdf_audit('appearance_update', 'settings', null, array('before' => $before, 'after' => array('default' => $def, 'allow_user' => $allow, 'accent' => $acc, 'tab_order' => $tabs)));
                self::go('appearance', 'm', 'appearance');
            }
            $domain = strtolower(trim(self::p_str('allowed_domain')));
            if ($domain !== '' && $domain[0] !== '@') {
                $domain = '@' . $domain;
            }
            if (!preg_match('/^@[a-z0-9.-]+\.[a-z]{2,}$/', $domain)) {
                self::go('settings', 'e', 'baddomain');
            }
            $new = array(
                'facility_name'       => mb_substr(self::p_str('facility_name'), 0, 120),
                'allowed_domain'      => $domain,
                'display_mode'        => self::p_str('display_mode') === 'theme' ? 'theme' : 'standalone',
                'show_header'         => self::p_int('show_header') === 1 ? 1 : 0,
                'show_footer'         => self::p_int('show_footer') === 1 ? 1 : 0,
                'logbook_page_id'     => max(0, self::p_int('logbook_page_id')),
                'admin_page_id'       => max(0, self::p_int('admin_page_id')),
                'delete_on_uninstall' => self::p_int('delete_on_uninstall') === 1 ? 1 : 0,
                'stay_signed_in_hours' => in_array(self::p_int('stay_signed_in_hours'), array(0, 16, 24, 72, 168, 336), true) ? self::p_int('stay_signed_in_hours') : 0,
                'update_url'          => esc_url_raw(trim((string) wp_unslash($_POST['update_url'] ?? '')), array('https')),
                'update_channel'      => self::p_str('update_channel') === 'test' ? 'test' : 'stable',
                'is_staging'          => self::p_int('is_staging') === 1 ? 1 : 0,
                // Attachments per post: every post when all are checked, else only the checked ones.
                'attach_posts'        => (function () {
                    global $wpdb;
                    $all  = array_map('strval', (array) $wpdb->get_col('SELECT unit_name FROM `' . CCDF_DB::t('post') . '` WHERE is_active = 1'));
                    $pick = array_values(array_intersect($all, array_map(function ($p) { return sanitize_text_field(wp_unslash((string) $p)); }, (array) ($_POST['attach_posts'] ?? array()))));
                    return count($pick) === count($all) ? null : $pick;
                })(),
            );
            if ($new['facility_name'] === '') {
                self::go('settings', 'e', 'required');
            }
            // Help document: none, a file (uploaded now or already in the Media Library) or a link.
            $hsrc = self::p_str('help_source');
            $new['help_source']   = in_array($hsrc, array('none', 'media', 'url'), true) ? $hsrc : 'none';
            $new['help_media_id'] = (int) CCDF_Settings::opt('help_media_id');
            $new['help_url']      = (string) CCDF_Settings::opt('help_url');
            if ($new['help_source'] === 'media') {
                if (!empty($_FILES['help_file']['name']) && (int) ($_FILES['help_file']['error'] ?? 0) !== UPLOAD_ERR_NO_FILE) {
                    if (!current_user_can('upload_files')) {
                        self::go('settings', 'e', 'helpupload');
                    }
                    require_once ABSPATH . 'wp-admin/includes/file.php';
                    require_once ABSPATH . 'wp-admin/includes/media.php';
                    require_once ABSPATH . 'wp-admin/includes/image.php';
                    $mid = media_handle_upload('help_file', 0, array('post_title' => 'Logbook Help'), array('test_form' => false, 'mimes' => CCDF_Settings::help_mimes()));
                    if (is_wp_error($mid)) {
                        set_transient('ccdf_help_err_' . get_current_user_id(), $mid->get_error_message(), 120);
                        self::go('settings', 'e', 'helpfile');
                    }
                    $new['help_media_id'] = (int) $mid;
                } else {
                    $pick = self::p_int('help_media_id');
                    if ($pick && in_array(get_post_mime_type($pick), CCDF_Settings::help_mimes(), true)) {
                        $new['help_media_id'] = $pick;
                    }
                }
                if (!$new['help_media_id'] || get_post_mime_type($new['help_media_id']) !== 'application/pdf') {
                    self::go('settings', 'e', 'helpnone');
                }
            } elseif ($new['help_source'] === 'url') {
                $hurl = esc_url_raw(trim((string) wp_unslash($_POST['help_url'] ?? '')), array('http', 'https'));
                if ($hurl === '') {
                    self::go('settings', 'e', 'helpurl');
                }
                $new['help_url'] = $hurl;
            }
            $before = wp_parse_args((array) get_option('ccdf_options', array()), CCDF_Settings::defaults());
            CCDF_Settings::update_opts($new);
            ccdf_audit('settings_update', 'settings', null, array('before' => $before, 'after' => $new));
            self::go('settings', 'm', 'settings');
        }

        if (!isset(self::ENTITIES[$entity])) {
            self::go(self::allowed_sections()[0] ?? 'users', 'e', 'badaction');
        }
        if (!$nonce_ok) {
            self::go($entity, 'e', 'nonce');
        }
        if (!self::can(self::ENTITIES[$entity]['section'])) {
            self::section_denied('post ' . $entity . ' ' . $action);
        }
        $id = self::p_int('id');
        $T  = function ($n) { return CCDF_DB::t($n); };

        // ===================== OUTSIDE-DOMAIN ACCOUNTS =====================
        if ($entity === 'user' && in_array($action, array('ext_active', 'approve', 'revoke'), true)) {
            $urow = $wpdb->get_row($wpdb->prepare('SELECT id, email FROM `' . $T('users') . '` WHERE id = %d', $id));
            if (!$urow) {
                self::go('user', 'e', 'notfound');
            }
            if (str_ends_with(strtolower($urow->email), CCDF_Settings::domain())) {
                self::go('user', 'e', 'badaction');
            }
            if (self::protected_target($urow->email)) {
                self::go('user', 'e', 'protected');
            }
            if ($action === 'ext_active') {
                $val = self::p_str('is_active') === '1' ? 1 : 0;
                $wpdb->update($T('users'), array('is_active' => $val), array('id' => (int) $urow->id));
                ccdf_audit($val ? 'external_user_activated' : 'external_user_deactivated', 'user', (int) $urow->id, array('email' => $urow->email));
                self::go('user', 'm', $val ? 'activated' : 'deactivated');
            }
            $val = $action === 'approve' ? 1 : 0;
            $wpdb->update($T('users'), array('approved' => $val), array('id' => (int) $urow->id));
            ccdf_audit($val ? 'external_user_approved' : 'external_user_revoked', 'user', (int) $urow->id, array('email' => $urow->email));
            self::go('user', 'm', $val ? 'approved' : 'revoked');
        }

        if ($action === 'set_active' && $entity !== 'log') {
            self::set_active($entity, $id, self::p_int('value') === 1);
        }

        switch ($entity) {
            case 'log':
                self::post_log($action, $id);
                break;
            case 'shift':
                self::post_shift($action, $id);
                break;
            case 'user':
                self::post_user($action, $id);
                break;
            case 'postcat':
                self::post_postcat($action, $id);
                break;
            case 'post':
                self::post_post($action, $id);
                break;
            case 'logcat':
                self::post_logcat($action, $id);
                break;
            case 'quick':
                self::post_quick($action, $id);
                break;
        }
        self::go($entity, 'e', 'badaction');
    }

    private static function post_log($action, $id)
    {
        global $wpdb;
        $L   = CCDF_DB::t('unit_logs');
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, log_date, unit, entry_time, category, is_voided, void_reason FROM `{$L}` WHERE id = %d", $id));
        if (!$row) {
            self::go('log', 'e', 'notfound');
        }
        if ($action === 'void') {
            $reason = self::p_str('reason');
            if (mb_strlen($reason) < 5) {
                self::go('log', 'e', 'reason');
            }
            if (mb_strlen($reason) > 500) {
                self::go('log', 'e', 'toolong');
            }
            if ((int) $row->is_voided === 1) {
                self::go('log', 'e', 'alreadyvoided');
            }
            $ok = $wpdb->update($L,
                array('is_voided' => 1, 'voided_by' => (int) CCDF_Auth::ctx()['id'], 'voided_at' => gmdate('Y-m-d H:i:s'), 'void_reason' => $reason),
                array('id' => $id), array('%d', '%d', '%s', '%s'), array('%d'));
            if ($ok === false) {
                error_log('CCDF void failed: ' . $wpdb->last_error);
                self::go('log', 'e', 'db');
            }
            ccdf_audit('log_void', 'log_entry', $id, array('date' => $row->log_date, 'unit' => $row->unit, 'time' => $row->entry_time, 'category' => $row->category, 'reason' => $reason));
            self::go('log', 'm', 'voided');
        }
        if ($action === 'restore') {
            if ((int) $row->is_voided !== 1) {
                self::go('log', 'e', 'badaction');
            }
            $ok = $wpdb->query($wpdb->prepare("UPDATE `{$L}` SET is_voided = 0, voided_by = NULL, voided_at = NULL, void_reason = NULL WHERE id = %d", $id));
            if ($ok === false) {
                error_log('CCDF restore failed: ' . $wpdb->last_error);
                self::go('log', 'e', 'db');
            }
            ccdf_audit('log_restore', 'log_entry', $id, array('date' => $row->log_date, 'unit' => $row->unit, 'time' => $row->entry_time, 'previous_void_reason' => $row->void_reason));
            self::go('log', 'm', 'restored');
        }
    }

    private static function post_shift($action, $id)
    {
        global $wpdb;
        if ($action !== 'add' && $action !== 'edit') {
            return;
        }
        $S     = CCDF_DB::t('shift_cards');
        $name  = self::p_str('name');
        $start = self::norm_time(self::p_str('start_time'));
        $end   = self::norm_time(self::p_str('end_time'));
        if ($name === '') {
            self::go('shift', 'e', 'required');
        }
        if (mb_strlen($name) > 40) {
            self::go('shift', 'e', 'toolong');
        }
        if ($start === null || $end === null) {
            self::go('shift', 'e', 'time');
        }
        if ($action === 'add') {
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM `{$S}` WHERE name = %s", $name))) {
                self::go('shift', 'e', 'duplicate');
            }
            // card_letter is no longer used; filled with the first letter of the name (column is NOT NULL).
            $letter = preg_match('/[A-Za-z]/', $name, $lm) ? strtoupper($lm[0]) : 'X';
            $ok = $wpdb->insert($S,
                array('name' => $name, 'card_letter' => $letter, 'start_time' => $start, 'end_time' => $end, 'sort_order' => min(255, self::next_sort('shift_cards')), 'is_active' => 1),
                array('%s', '%s', '%s', '%s', '%d', '%d'));
            if ($ok === false) {
                error_log('CCDF shift add failed: ' . $wpdb->last_error);
                self::go('shift', 'e', 'db');
            }
            ccdf_audit('shift_card_add', 'shift_card', (int) $wpdb->insert_id, array('name' => $name, 'start' => $start, 'end' => $end));
            self::go('shift', 'm', 'added');
        }
        $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$S}` WHERE id = %d", $id));
        if (!$old) {
            self::go('shift', 'e', 'notfound');
        }
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM `{$S}` WHERE name = %s AND id <> %d", $name, $id))) {
            self::go('shift', 'e', 'duplicate');
        }
        if ($wpdb->update($S, array('name' => $name, 'start_time' => $start, 'end_time' => $end), array('id' => $id), array('%s', '%s', '%s'), array('%d')) === false) {
            error_log('CCDF shift edit failed: ' . $wpdb->last_error);
            self::go('shift', 'e', 'db');
        }
        ccdf_audit('shift_card_edit', 'shift_card', $id, array(
            'old' => array('name' => $old->name, 'start' => $old->start_time, 'end' => $old->end_time),
            'new' => array('name' => $name, 'start' => $start, 'end' => $end),
        ));
        self::go('shift', 'm', 'updated');
    }

    private static function post_user($action, $id)
    {
        global $wpdb;
        $U = CCDF_DB::t('users');
        if ($action === 'add' || $action === 'delete') {
            self::go('user', 'e', 'wpmanaged');     // accounts come from WordPress registration
        }
        if ($action === 'rank_defaults' || $action === 'rank_apply') {
            self::post_rank_defaults($action);
        }
        if ($action === 'delete_account') {
            self::post_delete_account($id);
        }
        if ($action !== 'edit') {
            return;
        }
        $c      = CCDF_Auth::ctx();
        $role   = self::p_str('role');
        $active = self::p_int('is_active') === 1 ? 1 : 0;
        // "Read-Only" is kept on the WordPress profile (ccdf_access); the logbook role itself stays as it was.
        $read_only = $role === 'Read-Only';
        if ($read_only) {
            $role = (string) $wpdb->get_var($wpdb->prepare("SELECT role FROM `{$U}` WHERE id = %d", $id)) ?: 'Officer';
        }
        if (!in_array($role, array('Officer', 'Supervisor', 'Admin'), true)) {
            self::go('user', 'e', 'badrole');
        }
        $old = $wpdb->get_row($wpdb->prepare("SELECT id, email, role, is_active FROM `{$U}` WHERE id = %d", $id));
        if (!$old) {
            self::go('user', 'e', 'notfound');
        }
        if (self::protected_target($old->email)) {
            self::go('user', 'e', 'protected');
        }
        if ($role === 'Admin' && $old->role !== 'Admin' && !$c['is_admin']) {
            self::go('user', 'e', 'noadminrole');
        }
        if (!$active && (int) $old->id === (int) $c['id']) {
            self::go('user', 'e', 'selfdeactivate');
        }
        // Rank: the choices of the rank_field profile field (User Registration & Membership), saved to the profile.
        $rank_old = $rank_new = null;
        $rank_opts = ccdf_rank_options();
        $wpu_edit  = get_user_by('email', $old->email);
        if ($rank_opts && isset($_POST['rank']) && $wpu_edit) {
            $rank_new = self::p_str('rank');
            $rank_old = ccdf_user_rank($wpu_edit->ID);
            if ($rank_new !== '' && !isset($rank_opts[$rank_new]) && $rank_new !== $rank_old) {
                self::go('user', 'e', 'badrank');   // an existing value that is no longer a choice may be kept
            }
            if ($rank_new !== $rank_old) {
                ccdf_set_user_rank($wpu_edit->ID, $rank_new);   // a Civilian rank also sets the Subscriber role
            }
        }
        $access_old = $access_new = null;
        if ($wpu_edit) {
            delete_user_meta($wpu_edit->ID, 'ccdf_rank_default_pending');   // set by hand now: the rank default no longer applies
            $access_old = ccdf_user_access($wpu_edit->ID);
            $access_new = $read_only ? 'read' : '';
            if ($access_new === 'read') {
                update_user_meta($wpu_edit->ID, 'ccdf_access', 'read');
            } else {
                delete_user_meta($wpu_edit->ID, 'ccdf_access');   // also clears an old "full" from 2.15.0
            }
        }
        if ($wpdb->update($U, array('role' => $role, 'is_active' => $active), array('id' => $id), array('%s', '%d'), array('%d')) === false) {
            error_log('CCDF user edit failed: ' . $wpdb->last_error);
            self::go('user', 'e', 'db');
        }
        if ($wpu_edit && $role !== $old->role) {
            CCDF_Auth::set_super_role($wpu_edit, $role === 'Admin');   // logbook Admin = WordPress role Super User
        }
        ccdf_audit('user_edit', 'user', $id, array(
            'email' => $old->email,
            'old'   => array('role' => $old->role, 'active' => (int) $old->is_active),
            'new'   => array('role' => $role, 'active' => $active),
            'rank'  => ($rank_new !== null && $rank_new !== $rank_old) ? array('old' => $rank_old, 'new' => $rank_new) : null,
            'access' => ($access_new !== null && $access_new !== $access_old) ? array('old' => $access_old === 'read' ? 'Read-Only' : $old->role, 'new' => $access_new === 'read' ? 'Read-Only' : $role) : null,
        ));
        self::go('user', 'm', 'updated');
    }

    /**
     * Deletes an account: the website (WordPress) account and the logbook account. Past log entries keep the
     * person's name: a logbook record that has entries stays, hidden and inactive; one with none is removed.
     * Only for people who may delete website accounts; never yourself or a site administrator.
     */
    private static function post_delete_account($id)
    {
        global $wpdb;
        $U   = CCDF_DB::t('users');
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, email, display_name FROM `{$U}` WHERE id = %d", $id));
        if (!$row) {
            self::go('user', 'e', 'notfound');
        }
        if (!current_user_can('delete_users')) {
            self::go('user', 'e', 'nodelete');
        }
        if ((int) $row->id === (int) CCDF_Auth::ctx()['id']) {
            self::go('user', 'e', 'selfdelete');
        }
        $wpu = get_user_by('email', $row->email);
        if ($wpu && (user_can($wpu, 'manage_options') || (int) $wpu->ID === get_current_user_id())) {
            self::go('user', 'e', 'deleteadmin');
        }
        if ($wpu) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            // Anything they wrote on the website (pages, posts) is kept and given to the person deleting them.
            if (!wp_delete_user($wpu->ID, get_current_user_id())) {
                self::go('user', 'e', 'db');
            }
        }
        $logs = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . ccdf_logs_source() . ' x WHERE user_id = %d', (int) $row->id));
        $removed = false;
        if ($logs === 0) {
            $removed = $wpdb->delete($U, array('id' => (int) $row->id), array('%d')) !== false;
        }
        if (!$removed) {
            $wpdb->update($U, array('is_active' => 0, 'wp_deleted' => 1), array('id' => (int) $row->id), array('%d', '%d'), array('%d'));
        }
        ccdf_audit('user_deleted', 'user', (int) $row->id, array('email' => $row->email, 'name' => $row->display_name, 'website_account' => $wpu ? 'deleted' : 'none', 'logbook_record' => $removed ? 'removed' : 'kept hidden (has ' . $logs . ' log entries)'));
        self::go('user', 'm', 'user_deleted');
    }

    /** Default logbook access by rank: save the table, or apply it to existing accounts. */
    private static function post_rank_defaults($action)
    {
        global $wpdb;
        $c    = CCDF_Auth::ctx();
        $opts = ccdf_rank_options();
        $defs = ccdf_rank_access_defaults();
        $new  = array();
        foreach ((array) ($_POST['rank_access'] ?? array()) as $rank => $acc) {
            $rank = sanitize_text_field(wp_unslash((string) $rank));
            $acc  = sanitize_text_field(wp_unslash((string) $acc));
            if ($rank === '' || !isset($opts[$rank]) || !in_array($acc, ccdf_access_levels(), true)) {
                continue;
            }
            if ($acc === 'Admin' && !$c['is_admin'] && ($defs[$rank] ?? '') !== 'Admin') {
                self::go('user', 'e', 'noadminrole');
            }
            $new[$rank] = $acc;
        }
        // Ranks no longer offered by rank_field keep their saved default (they may come back).
        foreach ($defs as $rank => $acc) {
            if (!isset($opts[$rank])) {
                $new[$rank] = $acc;
            }
        }
        if ($new !== $defs) {
            update_option('ccdf_rank_access', $new, false);
            ccdf_audit('rank_defaults_saved', 'settings', null, array('before' => $defs, 'after' => $new));
        }
        if ($action === 'rank_defaults') {
            self::go('user', 'm', 'rank_defaults');
        }
        // Apply to existing accounts (facility email, not WordPress Administrators, not yourself).
        $U = CCDF_DB::t('users');
        $n = 0;
        foreach ((array) $wpdb->get_results("SELECT id, email FROM `{$U}` WHERE is_active = 1") as $r) {
            if ((int) $r->id === (int) $c['id']) {
                continue;
            }
            $wpu = get_user_by('email', $r->email);
            if (!$wpu || self::protected_target($r->email)) {
                continue;
            }
            if (ccdf_apply_rank_default($wpu, true, 'apply_existing') !== '') {
                $n++;
            }
        }
        set_transient('ccdf_rank_applied_' . get_current_user_id(), $n, 120);
        self::go('user', 'm', 'rank_applied');
    }

    private static function post_postcat($action, $id)
    {
        global $wpdb;
        $PC = CCDF_DB::t('post_categories');
        $P  = CCDF_DB::t('post');
        if ($action === 'add' || $action === 'edit') {
            $name = self::p_str('name');
            if ($name === '') {
                self::go('postcat', 'e', 'required');
            }
            if (mb_strlen($name) > 100) {
                self::go('postcat', 'e', 'toolong');
            }
            if ($action === 'add') {
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM `{$PC}` WHERE category_name = %s", $name))) {
                    self::go('postcat', 'e', 'duplicate');
                }
                if ($wpdb->insert($PC, array('category_name' => $name, 'sort_order' => self::next_sort('post_categories'), 'is_active' => 1), array('%s', '%d', '%d')) === false) {
                    error_log('CCDF postcat add failed: ' . $wpdb->last_error);
                    self::go('postcat', 'e', 'db');
                }
                ccdf_audit('post_category_add', 'post_category', (int) $wpdb->insert_id, array('name' => $name));
                self::go('postcat', 'm', 'added');
            }
            $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$PC}` WHERE id = %d", $id));
            if (!$old) {
                self::go('postcat', 'e', 'notfound');
            }
            if ($wpdb->get_var($wpdb->prepare("SELECT id FROM `{$PC}` WHERE category_name = %s AND id <> %d", $name, $id))) {
                self::go('postcat', 'e', 'duplicate');
            }
            if ($name !== $old->category_name) {
                // posts store the category name as text, so rename them together
                $wpdb->query('START TRANSACTION');
                $a = $wpdb->update($PC, array('category_name' => $name), array('id' => $id), array('%s'), array('%d'));
                $b = $wpdb->update($P, array('category' => $name), array('category' => $old->category_name), array('%s'), array('%s'));
                if ($a === false || $b === false) {
                    $wpdb->query('ROLLBACK');
                    error_log('CCDF postcat rename failed: ' . $wpdb->last_error);
                    self::go('postcat', 'e', 'db');
                }
                $wpdb->query('COMMIT');
                ccdf_audit('post_category_rename', 'post_category', $id, array('old' => $old->category_name, 'new' => $name));
            }
            self::go('postcat', 'm', 'updated');
        }
        if ($action === 'delete') {
            $row = $wpdb->get_row($wpdb->prepare("SELECT id, category_name FROM `{$PC}` WHERE id = %d", $id));
            if (!$row) {
                self::go('postcat', 'e', 'notfound');
            }
            if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$P}` WHERE category = %s", $row->category_name)) > 0) {
                self::go('postcat', 'e', 'inuse');
            }
            if ($wpdb->delete($PC, array('id' => $id), array('%d')) === false) {
                error_log('CCDF postcat delete failed: ' . $wpdb->last_error);
                self::go('postcat', 'e', 'db');
            }
            ccdf_audit('post_category_delete', 'post_category', $id, array('name' => $row->category_name));
            self::go('postcat', 'm', 'deleted');
        }
    }

    private static function post_post($action, $id)
    {
        global $wpdb;
        $P = CCDF_DB::t('post');
        if ($action === 'add' || $action === 'edit') {
            $category = self::p_str('category');
            if ($category === '') {
                self::go('post', 'e', 'required');
            }
            if (!$wpdb->get_var($wpdb->prepare('SELECT id FROM `' . CCDF_DB::t('post_categories') . '` WHERE category_name = %s', $category))) {
                self::go('post', 'e', 'badref');
            }
            if ($action === 'add') {
                $name = self::p_str('unit_name');
                if ($name === '') {
                    self::go('post', 'e', 'required');
                }
                if (mb_strlen($name) > 100) {
                    self::go('post', 'e', 'toolong');
                }
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM `{$P}` WHERE unit_name = %s", $name))) {
                    self::go('post', 'e', 'duplicate');
                }
                if ($wpdb->insert($P, array('category' => $category, 'unit_name' => $name, 'sort_order' => self::next_sort('post'), 'is_active' => 1), array('%s', '%s', '%d', '%d')) === false) {
                    error_log('CCDF post add failed: ' . $wpdb->last_error);
                    self::go('post', 'e', 'db');
                }
                ccdf_audit('post_add', 'post', (int) $wpdb->insert_id, array('name' => $name, 'category' => $category));
                self::go('post', 'm', 'added');
            }
            $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$P}` WHERE id = %d", $id));
            if (!$old) {
                self::go('post', 'e', 'notfound');
            }
            // Name: unchanged when the field is missing (older form) or the same.
            $name = isset($_POST['unit_name']) ? self::p_str('unit_name') : $old->unit_name;
            if ($name === '') {
                self::go('post', 'e', 'required');
            }
            if (mb_strlen($name) > 100) {
                self::go('post', 'e', 'toolong');
            }
            $renamed = $name !== $old->unit_name;
            if ($renamed && $wpdb->get_var($wpdb->prepare("SELECT id FROM `{$P}` WHERE unit_name = %s AND id <> %d", $name, $id))) {
                self::go('post', 'e', 'duplicate');
            }
            $L = CCDF_DB::t('unit_logs');
            $wpdb->query('START TRANSACTION');
            $a = $wpdb->update($P, array('category' => $category, 'unit_name' => $name), array('id' => $id), array('%s', '%s'), array('%d'));
            // Log entries store the post name as text: rename them together so the history follows the post.
            $b = $renamed ? $wpdb->query($wpdb->prepare("UPDATE `{$L}` SET unit = %s WHERE unit = %s", $name, $old->unit_name)) : 0;
            if ($renamed && $b !== false && ccdf_archive_years()) {
                $b2 = $wpdb->query($wpdb->prepare('UPDATE `' . CCDF_DB::t('unit_logs_archive') . '` SET unit = %s WHERE unit = %s', $name, $old->unit_name));
                $b  = $b2 === false ? false : $b + $b2;
            }
            if ($a === false || $b === false) {
                $wpdb->query('ROLLBACK');
                error_log('CCDF post edit failed: ' . $wpdb->last_error);
                self::go('post', 'e', 'db');
            }
            $wpdb->query('COMMIT');
            if ($renamed) {
                ccdf_audit('post_rename', 'post', $id, array('old' => $old->unit_name, 'new' => $name, 'log_entries_updated' => (int) $b));
            }
            if ($category !== $old->category) {
                ccdf_audit('post_edit', 'post', $id, array('name' => $name, 'old_category' => $old->category, 'new_category' => $category));
            }
            self::go('post', 'm', $renamed ? 'renamed' : 'updated');
        }
        if ($action === 'delete') {
            $row = $wpdb->get_row($wpdb->prepare("SELECT id, unit_name FROM `{$P}` WHERE id = %d", $id));
            if (!$row) {
                self::go('post', 'e', 'notfound');
            }
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . ccdf_logs_source() . ' x WHERE unit = %s', $row->unit_name)) > 0) {
                self::go('post', 'e', 'inuse');
            }
            if ($wpdb->delete($P, array('id' => $id), array('%d')) === false) {
                error_log('CCDF post delete failed: ' . $wpdb->last_error);
                self::go('post', 'e', 'db');
            }
            ccdf_audit('post_delete', 'post', $id, array('name' => $row->unit_name));
            self::go('post', 'm', 'deleted');
        }
    }

    private static function post_logcat($action, $id)
    {
        global $wpdb;
        $LC = CCDF_DB::t('log_categories');
        $Q  = CCDF_DB::t('quick_actions');
        $L  = CCDF_DB::t('unit_logs');
        if ($action === 'add' || $action === 'edit') {
            $name = self::p_str('name');
            if ($name === '') {
                self::go('logcat', 'e', 'required');
            }
            if (mb_strlen($name) > 50) {      // unit_logs.category is varchar(50)
                self::go('logcat', 'e', 'toolong');
            }
            if ($action === 'add') {
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM `{$LC}` WHERE category_name = %s", $name))) {
                    self::go('logcat', 'e', 'duplicate');
                }
                if ($wpdb->insert($LC, array('category_name' => $name, 'sort_order' => self::next_sort('log_categories'), 'is_active' => 1), array('%s', '%d', '%d')) === false) {
                    error_log('CCDF logcat add failed: ' . $wpdb->last_error);
                    self::go('logcat', 'e', 'db');
                }
                ccdf_audit('log_category_add', 'log_category', (int) $wpdb->insert_id, array('name' => $name));
                self::go('logcat', 'm', 'added');
            }
            $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$LC}` WHERE id = %d", $id));
            if (!$old) {
                self::go('logcat', 'e', 'notfound');
            }
            if ($name !== $old->category_name) {
                if (ccdf_category_lock_reason($old->category_name) !== '') {     // the app depends on this exact name
                    self::go('logcat', 'e', 'locked');
                }
                if ($wpdb->get_var($wpdb->prepare("SELECT id FROM `{$LC}` WHERE category_name = %s AND id <> %d", $name, $id))) {
                    self::go('logcat', 'e', 'duplicate');
                }
                $wpdb->query('START TRANSACTION');
                $a = $wpdb->update($LC, array('category_name' => $name), array('id' => $id), array('%s'), array('%d'));
                $b = $wpdb->update($Q, array('category' => $name), array('category' => $old->category_name), array('%s'), array('%s'));
                // Renames are global: existing log entries take the new name too.
                $cc = $wpdb->update($L, array('category' => $name), array('category' => $old->category_name), array('%s'), array('%s'));
                if ($cc !== false && ccdf_archive_years()) {
                    $c2 = $wpdb->update(CCDF_DB::t('unit_logs_archive'), array('category' => $name), array('category' => $old->category_name), array('%s'), array('%s'));
                    $cc = $c2 === false ? false : $cc + $c2;
                }
                if ($a === false || $b === false || $cc === false) {
                    $wpdb->query('ROLLBACK');
                    error_log('CCDF logcat rename failed: ' . $wpdb->last_error);
                    self::go('logcat', 'e', 'db');
                }
                $wpdb->query('COMMIT');
                ccdf_audit('log_category_rename', 'log_category', $id, array('old' => $old->category_name, 'new' => $name, 'log_entries_updated' => (int) $cc, 'quick_actions_updated' => (int) $b));
            }
            self::go('logcat', 'm', 'updated');
        }
        if ($action === 'delete') {
            $row = $wpdb->get_row($wpdb->prepare("SELECT id, category_name FROM `{$LC}` WHERE id = %d", $id));
            if (!$row) {
                self::go('logcat', 'e', 'notfound');
            }
            if (ccdf_category_lock_reason($row->category_name) !== '') {
                self::go('logcat', 'e', 'locked');
            }
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . ccdf_logs_source() . ' x WHERE category = %s', $row->category_name)) > 0
                || (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$Q}` WHERE category = %s", $row->category_name)) > 0) {
                self::go('logcat', 'e', 'inuse');
            }
            if ($wpdb->delete($LC, array('id' => $id), array('%d')) === false) {
                error_log('CCDF logcat delete failed: ' . $wpdb->last_error);
                self::go('logcat', 'e', 'db');
            }
            ccdf_audit('log_category_delete', 'log_category', $id, array('name' => $row->category_name));
            self::go('logcat', 'm', 'deleted');
        }
    }

    private static function post_quick($action, $id)
    {
        global $wpdb;
        $Q = CCDF_DB::t('quick_actions');
        if ($action === 'add' || $action === 'edit') {
            $label       = self::p_str('button_label');
            $category    = self::p_str('category');
            $details     = self::p_text('details');
            $placeholder = self::p_str('placeholder');
            $color       = ccdf_sanitize_color(self::p_str('color'));
            $danger      = $color === '#dc2626' ? 1 : 0;     // kept for older code that reads is_danger
            // Posts this button is limited to (none checked = every post).
            $valid_ids = array_map('intval', (array) $wpdb->get_col('SELECT id FROM `' . CCDF_DB::t('post') . '`'));
            $post_ids  = array();
            foreach ((array) ($_POST['post_ids'] ?? array()) as $pid) {
                $pid = (int) $pid;
                if ($pid > 0 && in_array($pid, $valid_ids, true)) {
                    $post_ids[] = $pid;
                }
            }
            $post_ids = array_values(array_unique($post_ids));
            sort($post_ids);
            $post_csv = implode(',', $post_ids);
            if ($label === '' || $category === '') {
                self::go('quick', 'e', 'required');
            }
            if (mb_strlen($label) > 100 || mb_strlen($details) > 5000 || mb_strlen($placeholder) > 255) {
                self::go('quick', 'e', 'toolong');
            }
            if (!$wpdb->get_var($wpdb->prepare('SELECT id FROM `' . CCDF_DB::t('log_categories') . '` WHERE category_name = %s', $category))) {
                self::go('quick', 'e', 'badref');
            }
            $data = array('button_label' => $label, 'category' => $category, 'details' => $details, 'placeholder' => $placeholder, 'is_danger' => $danger, 'color' => $color, 'post_ids' => $post_csv);
            if ($action === 'add') {
                $data += array('sort_order' => self::next_sort('quick_actions'), 'is_active' => 1);
                if ($wpdb->insert($Q, $data, array('%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d')) === false) {
                    error_log('CCDF quick add failed: ' . $wpdb->last_error);
                    self::go('quick', 'e', 'db');
                }
                ccdf_audit('quick_action_add', 'quick_action', (int) $wpdb->insert_id, array('label' => $label, 'category' => $category, 'post_ids' => $post_csv === '' ? 'all' : $post_csv));
                self::go('quick', 'm', 'added');
            }
            $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$Q}` WHERE id = %d", $id));
            if (!$old) {
                self::go('quick', 'e', 'notfound');
            }
            if ($wpdb->update($Q, $data, array('id' => $id), array('%s', '%s', '%s', '%s', '%d', '%s', '%s'), array('%d')) === false) {
                error_log('CCDF quick edit failed: ' . $wpdb->last_error);
                self::go('quick', 'e', 'db');
            }
            ccdf_audit('quick_action_edit', 'quick_action', $id, array(
                'old' => array('label' => $old->button_label, 'category' => $old->category, 'details' => $old->details, 'placeholder' => $old->placeholder, 'color' => (string) ($old->color ?? ''), 'post_ids' => (string) ($old->post_ids ?? '') ?: 'all'),
                'new' => array('label' => $label, 'category' => $category, 'details' => $details, 'placeholder' => $placeholder, 'color' => $color, 'post_ids' => $post_csv ?: 'all'),
            ));
            self::go('quick', 'm', 'updated');
        }
        if ($action === 'delete') {
            $row = $wpdb->get_row($wpdb->prepare("SELECT id, button_label FROM `{$Q}` WHERE id = %d", $id));
            if (!$row) {
                self::go('quick', 'e', 'notfound');
            }
            if ($wpdb->delete($Q, array('id' => $id), array('%d')) === false) {
                error_log('CCDF quick delete failed: ' . $wpdb->last_error);
                self::go('quick', 'e', 'db');
            }
            ccdf_audit('quick_action_delete', 'quick_action', $id, array('label' => $row->button_label));
            self::go('quick', 'm', 'deleted');
        }
    }

    // ------------------------------------------------------------------ user import
    /** Mirror every WordPress account into the logbook (outside-domain accounts arrive pending). */
    private static function sync_wp_users()
    {
        foreach (get_users(array('number' => 5000, 'orderby' => 'ID')) as $wu) {
            if (trim((string) $wu->user_email) === '') {
                self::$sync_skipped[] = array($wu->user_login . ' (no email)', 'the website account has no email address');
                continue;
            }
            if (!CCDF_Auth::sync_user($wu, false)) {
                global $wpdb;
                self::$sync_skipped[] = array($wu->user_email, 'database error: ' . $wpdb->last_error);
            }
        }
    }

    /** "GROUP BY" count map with case-insensitive keys (mirrors MySQL comparison). */
    private static function count_map($table, $column)
    {
        global $wpdb;
        $map = array();
        $tables = array(CCDF_DB::t($table));
        if ($table === 'unit_logs' && ccdf_archive_years()) {
            $tables[] = CCDF_DB::t('unit_logs_archive');     // archived entries still count (in use, Logs columns)
        }
        foreach ($tables as $tbl) {
            foreach ((array) $wpdb->get_results('SELECT `' . $column . '` AS k, COUNT(*) AS n FROM `' . $tbl . '` GROUP BY `' . $column . '`') as $r) {
                $key = is_numeric($r->k) ? (string) (int) $r->k : mb_strtolower((string) $r->k);
                $map[$key] = ($map[$key] ?? 0) + (int) $r->n;
            }
        }
        return $map;
    }

    private static function cnt($map, $key)
    {
        $key = is_int($key) ? (string) $key : mb_strtolower((string) $key);
        return (int) ($map[$key] ?? 0);
    }

    // ------------------------------------------------------------------ render
    public static function render($in_wpadmin)
    {
        global $wpdb;
        $c       = CCDF_Auth::ctx();
        $allowed = self::allowed_sections();
        if (!$allowed) {
            return '';
        }
        $section = self::g('ccdf_s');
        if ($section !== '' && in_array($section, self::all_sections(), true) && !self::can($section)) {
            self::section_denied('view ' . $section);
        }
        if (!in_array($section, $allowed, true)) {
            $section = $allowed[0];
        }
        $message = self::ok_msgs()[sanitize_key(self::g('ccdf_m'))] ?? '';
        $error   = self::err_msgs()[sanitize_key(self::g('ccdf_e'))] ?? '';
        if (self::g('ccdf_m') === 'archived') {
            $message = (string) get_transient('ccdf_archive_msg_' . get_current_user_id());
            delete_transient('ccdf_archive_msg_' . get_current_user_id());
        }
        if (self::g('ccdf_m') === 'rank_applied') {
            $n = (int) get_transient('ccdf_rank_applied_' . get_current_user_id());
            delete_transient('ccdf_rank_applied_' . get_current_user_id());
            $message = 'Default access by rank saved and applied to existing accounts: ' . $n . ' account' . ($n === 1 ? '' : 's') . ' changed (Site administrators and your own account are never changed).';
        }
        if (self::g('ccdf_e') === 'helpfile') {
            $error .= ' ' . (string) get_transient('ccdf_help_err_' . get_current_user_id());
            delete_transient('ccdf_help_err_' . get_current_user_id());
        }
        if (self::g('ccdf_e') === 'addon') {
            $error = (string) get_transient('ccdf_addon_err_' . get_current_user_id());
            delete_transient('ccdf_addon_err_' . get_current_user_id());
        }
        $addon_sections = self::addon_sections();
        $addon_html     = '';
        if (isset($addon_sections[$section])) {
            ob_start();
            call_user_func($addon_sections[$section]['render']);
            $addon_html = (string) ob_get_clean();
        }

        $T = array();
        foreach (CCDF_DB::TABLES as $n) {
            $T[$n] = CCDF_DB::t($n);
        }
        $data = array();

        // Lists that several sections use.
        $shift_cards = $wpdb->get_results("SELECT * FROM `{$T['shift_cards']}` ORDER BY sort_order ASC, name ASC");
        $log_cats    = $wpdb->get_results("SELECT * FROM `{$T['log_categories']}` ORDER BY sort_order ASC, category_name ASC");
        $post_cats   = $wpdb->get_results("SELECT * FROM `{$T['post_categories']}` ORDER BY sort_order ASC, category_name ASC");
        $domain      = CCDF_Settings::domain();
        $in_domain   = function ($u) use ($domain) {
            return str_ends_with(strtolower(trim((string) $u->email)), $domain);
        };
        $all_users = (array) $wpdb->get_results("SELECT * FROM `{$T['users']}` ORDER BY display_name ASC");
        $users     = array_values(array_filter($all_users, $in_domain));

        if ($section === 'shifts') {
            $m = self::count_map('unit_logs', 'shift_id');
            foreach ($shift_cards as $r) {
                $r->log_count = self::cnt($m, (int) $r->id);
            }
        }
        if ($section === 'users') {
            self::sync_wp_users();
            $all_users = (array) $wpdb->get_results("SELECT * FROM `{$T['users']}` ORDER BY display_name ASC");
            $users     = array_values(array_filter($all_users, $in_domain));
            $ext_users = array_values(array_filter($all_users, function ($u) use ($in_domain) { return !$in_domain($u); }));
            // Alphabetical by last name, then first initial (display names start with the initial, e.g. "J. Duda").
            $abc = function ($u) {
                $last = trim((string) ($u->last_name ?? ''));
                return mb_strtolower(($last !== '' ? $last : (string) $u->display_name) . ' ' . (string) ($u->first_initial ?? '') . ' ' . (string) $u->display_name);
            };
            usort($users, function ($a, $b) use ($abc) {
                return strnatcmp($abc($a), $abc($b));
            });
            usort($ext_users, function ($a, $b) use ($abc) {
                return array((int) $a->approved, $abc($a)) <=> array((int) $b->approved, $abc($b));
            });
            $m = self::count_map('unit_logs', 'user_id');
            $listed = $hidden = array();
            foreach ($users as $u) {
                $u->log_count = self::cnt($m, (int) $u->id);
                $u->wpu = get_user_by('email', $u->email);
                if ($u->wpu && (int) ($u->wp_deleted ?? 0) !== 1) {
                    $listed[] = $u;
                } else {
                    $hidden[] = $u;
                }
            }
            // Outside accounts: same rule - only those that still exist in WordPress are shown.
            $ext_listed = array();
            foreach ($ext_users as $x) {
                if (get_user_by('email', $x->email) && (int) ($x->wp_deleted ?? 0) !== 1) {
                    $ext_listed[] = $x;
                } else {
                    $x->log_count = self::cnt($m, (int) $x->id);
                    $hidden[] = $x;
                }
            }
            $data['users_listed']       = $listed;
            $data['users_hidden']       = $hidden;
            $data['users_hidden_count'] = count($hidden);
            $data['ext_users']          = $ext_listed;
            $data['wp_role_names']      = wp_roles()->get_names();
            $data['sync_skipped']       = self::$sync_skipped;
        }
        if ($section === 'posts' || $section === 'postcats') {
            $posts = $wpdb->get_results("SELECT * FROM `{$T['post']}` ORDER BY category ASC, sort_order ASC");
            $lm = self::count_map('unit_logs', 'unit');
            $pm = array();
            foreach ($posts as $p) {
                $p->log_count = self::cnt($lm, $p->unit_name);
                $k = mb_strtolower($p->category);
                $pm[$k] = ($pm[$k] ?? 0) + 1;
            }
            foreach ($post_cats as $pc) {
                $pc->post_count = self::cnt($pm, $pc->category_name);
            }
            $data['posts'] = $posts;
        }
        if ($section === 'logcats') {
            $lm = self::count_map('unit_logs', 'category');
            $qm = self::count_map('quick_actions', 'category');
            foreach ($log_cats as $lc) {
                $lc->log_count   = self::cnt($lm, $lc->category_name);
                $lc->quick_count = self::cnt($qm, $lc->category_name);
            }
        }
        if ($section === 'quick') {
            $data['quick_actions'] = $wpdb->get_results("SELECT * FROM `{$T['quick_actions']}` ORDER BY sort_order ASC, id ASC");
            $data['qa_posts']      = $wpdb->get_results("SELECT id, unit_name, category, is_active FROM `{$T['post']}` ORDER BY category ASC, sort_order ASC");
        }
        if ($section === 'logs') {
            $page = max(1, (int) self::g('lp'));
            list($lwhere, $lparams) = self::log_where($ferr);
            $data['log_filter_error'] = $ferr;
            $data['log_page']  = $page;
            $data['log_total'] = (int) $wpdb->get_var(self::prep('SELECT COUNT(*) ' . self::log_from() . " WHERE $lwhere", $lparams));
            $data['log_rows']  = $wpdb->get_results(self::prep(
                'SELECT l.*, s.name AS shift_card_name, u.display_name, vu.display_name AS voided_by_name ' . self::log_from() .
                " WHERE $lwhere ORDER BY l.log_date DESC, l.entry_time DESC, l.id DESC LIMIT " . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE), $lparams));
            $units = array_merge(
                (array) $wpdb->get_col("SELECT unit_name FROM `{$T['post']}`"),
                (array) $wpdb->get_col("SELECT DISTINCT unit FROM `{$T['unit_logs']}`")
            );
            $uniq = array();
            foreach ($units as $un) {
                $uniq[mb_strtolower($un)] = $uniq[mb_strtolower($un)] ?? $un;
            }
            natcasesort($uniq);
            $data['filter_units'] = array_values($uniq);
        }
        if ($section === 'audit') {
            $page = max(1, (int) self::g('ap'));
            list($awhere, $aparams) = self::audit_where($ferr);
            $data['audit_filter_error'] = $ferr;
            $data['audit_page']  = $page;
            $data['audit_total'] = (int) $wpdb->get_var(self::prep("SELECT COUNT(*) FROM `{$T['admin_audit_log']}` a WHERE $awhere", $aparams));
            $data['audit_rows']  = $wpdb->get_results(self::prep(
                "SELECT a.*, u.display_name AS admin_name FROM `{$T['admin_audit_log']}` a LEFT JOIN `{$T['users']}` u ON u.id = a.admin_user_id" .
                " WHERE $awhere ORDER BY a.id DESC LIMIT " . self::PAGE_SIZE . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE), $aparams));
            $data['audit_actions'] = $wpdb->get_col("SELECT DISTINCT action FROM `{$T['admin_audit_log']}` ORDER BY action");
            $data['audit_types']   = $wpdb->get_col("SELECT DISTINCT target_type FROM `{$T['admin_audit_log']}` WHERE target_type IS NOT NULL ORDER BY target_type");
        }

        if ($section === 'backups') {
            $data['backup_files']  = CCDF_Backup::files();
            $data['backup_opts']   = CCDF_Backup::opts();
            $data['backup_status'] = CCDF_Backup::status();
            $data['backup_next']   = wp_next_scheduled(CCDF_Backup::HOOK);
            $data['backup_dir']    = CCDF_Backup::dir();
        }

        $theme = CCDF_Frontend::enqueue_base();
        wp_enqueue_script('ccdf-admin');
        wp_add_inline_script('ccdf-admin', 'window.CCDF_ADMIN = ' . wp_json_encode(array(
            'restUrl' => esc_url_raw(rest_url('ccdf/v1/')),
            'nonce'   => wp_create_nonce('wp_rest'),
        )) . ';', 'before');

        $admin_nonce  = wp_create_nonce('ccdf_admin');
        $export_nonce = wp_create_nonce('ccdf_export');
        $facility     = (string) CCDF_Settings::opt('facility_name');
        ob_start();
        include CCDF_DIR . 'templates/admin.php';
        return ccdf_compact_html(ob_get_clean());
    }

    // ------------------------------------------------------------------ render helpers (used by the template)
    public static function hidden($entity, $action, $id = null)
    {
        echo '<input type="hidden" name="ccdf_admin_post" value="1">';
        echo '<input type="hidden" name="ccdf_nonce" value="' . esc_attr(wp_create_nonce('ccdf_admin')) . '">';
        echo '<input type="hidden" name="entity" value="' . esc_attr($entity) . '">';
        echo '<input type="hidden" name="ccdf_action" value="' . esc_attr($action) . '">';
        if ($id !== null) {
            echo '<input type="hidden" name="id" value="' . esc_attr($id) . '">';
        }
    }

    public static function filter_hidden($keys)
    {
        foreach ($keys as $k) {
            if (self::g($k) !== '') {
                echo '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr(self::g($k)) . '">';
            }
        }
    }

    public static function toggle_form($entity, $row, $locked = false)
    {
        $active = (int) $row->is_active === 1;
        if ($locked && $active) {
            echo '<button type="button" class="btn-danger" disabled title="Required by the system">⏸ Deactivate</button>';
            return;
        }
        echo '<form method="post" action="' . esc_url(self::url(array('ccdf_s' => self::ENTITIES[$entity]['section']))) . '"' . ($active ? ' data-confirm="Deactivate this item? It will disappear from the logbook, but existing log entries are not affected."' : '') . '>';
        self::hidden($entity, 'set_active', $row->id);
        echo '<input type="hidden" name="value" value="' . ($active ? '0' : '1') . '">';
        echo $active ? '<button type="submit" class="btn-danger">⏸ Deactivate</button>' : '<button type="submit" class="btn-ok">▶ Activate</button>';
        echo '</form>';
    }

    public static function delete_form($entity, $id, $blocked_reason = '')
    {
        if ($blocked_reason !== '') {
            echo '<button type="button" class="btn-delete" disabled title="' . esc_attr($blocked_reason) . '">🗑 Delete</button>';
            return;
        }
        echo '<form method="post" action="' . esc_url(self::url(array('ccdf_s' => self::ENTITIES[$entity]['section']))) . '" data-confirm="Permanently delete this item? This cannot be undone.">';
        self::hidden($entity, 'delete', $id);
        echo '<button type="submit" class="btn-delete">🗑 Delete</button></form>';
    }

    public static function edit_btn($modal, $data)
    {
        echo '<button type="button" class="btn-edit" data-edit="' . esc_attr($modal) . '" data-row="' . esc_attr(wp_json_encode($data)) . '">✏️ Edit</button>';
    }

    /** "Button color" picker: Default swatch, preset swatches and a custom color input. */
    public static function qa_color_field($value = '', $data_field = false)
    {
        $value = ccdf_sanitize_color($value);
        echo '<div class="form-group qa-color" data-color-field>';
        echo '<span class="field-label-plain">Button color</span>';
        echo '<input type="hidden" name="color" value="' . esc_attr($value) . '"' . ($data_field ? ' data-field="color"' : '') . '>';
        echo '<div class="swatches" role="radiogroup" aria-label="Button color">';
        echo '<button type="button" class="swatch swatch-default" data-color="" title="Default (grey)" aria-label="Default">Aa</button>';
        foreach (ccdf_qa_color_presets() as $hex => $name) {
            echo '<button type="button" class="swatch" data-color="' . esc_attr($hex) . '" title="' . esc_attr($name) . '" aria-label="' . esc_attr($name) . '" style="background:' . esc_attr($hex) . '"></button>';
        }
        echo '<label class="swatch-custom" title="Pick any color"><input type="color" value="' . esc_attr($value ?: '#2563eb') . '" aria-label="Custom color"> Custom</label>';
        echo '</div>';
        echo '<div class="qa-preview-row"><span class="muted">Preview:</span> <span class="quick-btn qa-preview">Button</span></div>';
        echo '</div>';
    }

    /** "Available on posts" check boxes for a quick action (none checked = every post). */
    public static function qa_posts_field($posts, $selected = array(), $data_field = false)
    {
        echo '<fieldset class="form-group qa-posts"><legend>Available on posts</legend>';
        echo '<div class="qa-posts-tools"><button type="button" class="btn-secondary btn-small" data-qa-posts="all">Check all</button> <button type="button" class="btn-secondary btn-small" data-qa-posts="none">Clear</button> <span class="muted">Leave every box unchecked to show the button on <strong>all</strong> posts.</span></div>';
        echo '<div class="check-grid">';
        $group = null;
        foreach ($posts as $p) {
            if ($p->category !== $group) {
                $group = $p->category;
                echo '<div class="check-group">' . esc_html($group) . '</div>';
            }
            echo '<label class="check"><input type="checkbox" name="post_ids[]" value="' . (int) $p->id . '"' . ($data_field ? ' data-multi="post_ids"' : '')
                . (in_array((int) $p->id, $selected, true) ? ' checked' : '') . '> ' . esc_html($p->unit_name)
                . ((int) $p->is_active ? '' : ' <span class="muted">(inactive)</span>') . '</label>';
        }
        echo '</div></fieldset>';
    }

    public static function status_badge($row)
    {
        return '<span class="badge' . ((int) $row->is_active ? '' : ' off') . '">' . ((int) $row->is_active ? 'Active' : 'Inactive') . '</span>';
    }

    public static function move_cells()
    {
        echo '<td class="no-print"><button type="button" class="btn-move" data-dir="up" aria-label="Move up">▲</button> <button type="button" class="btn-move" data-dir="down" aria-label="Move down">▼</button></td>';
    }

    public static function pager($section, $keys, $page_key, $page, $total)
    {
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        if ($pages <= 1) {
            return;
        }
        $args = array('ccdf_s' => $section) + self::filter_args($keys, $_GET);
        echo '<div class="pager no-print">';
        if ($page > 1) {
            echo '<a class="btn btn-secondary btn-small" href="' . esc_url(self::url(array_merge($args, array($page_key => $page - 1)))) . '">&laquo; Previous</a>';
        }
        echo '<span class="muted">Page ' . (int) $page . ' of ' . (int) $pages . '</span>';
        if ($page < $pages) {
            echo '<a class="btn btn-secondary btn-small" href="' . esc_url(self::url(array_merge($args, array($page_key => $page + 1)))) . '">Next &raquo;</a>';
        }
        echo '</div>';
    }

    /** Export link keeping the current filters. */
    public static function export_url($which, $keys)
    {
        $args = self::filter_args($keys, $_GET);
        unset($args['lp'], $args['ap']);
        $args['ccdf_export'] = $which;
        $args['_ccdfnonce']  = wp_create_nonce('ccdf_export');
        return self::url($args);
    }
}
