<?php
/**
 * CCDF Booking Intake module.
 *   [ccdf_booking_intake]                 the intake board (login required, never cached, full window)
 *   ccdf_app_quick_buttons                📋 BOOKING INTAKE button on the Shift Log Entry screen (posts chosen in the settings)
 *   GET  ccdf/v1/booking-intake           active rows + configuration
 *   POST ccdf/v1/booking-intake/add       new person          -> BOOKING INTAKE ADDED   (shift log)
 *   POST ccdf/v1/booking-intake/update    one field changed   -> BOOKING INTAKE UPDATE  (shift log)
 *   POST ccdf/v1/booking-intake/reorder   drag and drop order (not logged)
 *   POST ccdf/v1/booking-intake/clear     person leaves intake -> BOOKING INTAKE CLEARED (shift log)
 *   POST ccdf/v1/booking-intake/watch     watch log started (8-hour alert) -> BOOKING WATCH LOG STARTED (shift log)
 *   POST ccdf/v1/booking-intake/check     security check done while on watch; next reminder at a random 11-15 minutes
 *   Admin Panel > Booking Intake          settings section (WordPress Administrators only)
 */
if (!defined('ABSPATH')) {
    exit;
}

class CCDF_BI_Plugin
{
    const NS = 'ccdf/v1';

    public static function init()
    {
        self::ensure_log_category();
        add_shortcode('ccdf_booking_intake', array(__CLASS__, 'shortcode'));
        add_filter('ccdf_page_shortcodes', function ($t) {
            $t[] = 'ccdf_booking_intake';
            return $t;
        });
        add_filter('ccdf_log_block_titles', function ($t) {
            return array_merge($t, ccdf_bi_titles());
        });
        add_filter('ccdf_log_block_styles', function ($s) {
            return array_merge($s, ccdf_bi_title_styles());
        });
        add_filter('ccdf_standalone_styles', function ($h) {
            $h[] = 'ccdf-booking-intake';
            return $h;
        });
        add_filter('ccdf_standalone_scripts', function ($h) {
            $h[] = 'ccdf-booking-intake';
            $h[] = 'ccdf-booking-intake-button';
            $h[] = 'ccdf-bi-admin';             // Admin Panel > Booking Intake on the front-end panel page
            return $h;
        });
        add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('ccdf_app_quick_buttons', array(__CLASS__, 'entry_button'));
        add_action('ccdf_app_enqueue', array(__CLASS__, 'enqueue_button'));
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('admin_menu', array(__CLASS__, 'menu'), 21);
        add_filter('ccdf_admin_sections', array(__CLASS__, 'admin_section'));
    }

    public static function register_assets()
    {
        wp_register_style('ccdf-booking-intake', CCDF_BI_URL . 'assets/intake.css', array('ccdf'), CCDF_BI_VERSION);
        wp_register_script('ccdf-booking-intake', CCDF_BI_URL . 'assets/intake.js', array(), CCDF_BI_VERSION, true);
        wp_register_script('ccdf-booking-intake-button', CCDF_BI_URL . 'assets/entry-button.js', array('ccdf-app'), CCDF_BI_VERSION, true);
    }

    // ------------------------------------------------------------------ Shift Log Entry: one button
    /** Keeps the BOOKING INTAKE log category in the logbook's list (re-adds it if it was deleted). */
    public static function ensure_log_category()
    {
        global $wpdb;
        $cat = (string) (ccdf_bi_settings()['category'] ?: 'BOOKING INTAKE');
        if (get_transient('ccdf_bi_cat_ok') === $cat) {
            return;
        }
        $LC = CCDF_DB::t('log_categories');
        $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM `{$LC}` WHERE category_name = %s", $cat));
        if (!$id) {
            $next = (int) $wpdb->get_var("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM `{$LC}`");
            $wpdb->insert($LC, array('category_name' => $cat, 'sort_order' => $next, 'is_active' => 1));
        }
        set_transient('ccdf_bi_cat_ok', $cat, HOUR_IN_SECONDS);
    }

    public static function entry_button()
    {
        $url = ccdf_bi_page_url();
        if ($url === '') {
            return;
        }
        $s = ccdf_bi_settings();
        echo '<a id="btn-booking-intake" href="' . esc_url($url) . '" data-open="' . esc_attr($s['open_in']) . '" data-posts="' . esc_attr(wp_json_encode(self::board_button_posts())) . '" class="quick-btn colored hidden ccdf-bi-open" style="'
            . esc_attr(ccdf_qa_style('#1e40af')) . '" title="Open the Booking Intake board">📋 BOOKING INTAKE</a>';
        if (ccdf_bi_view_posts()) {
            echo '<a id="btn-booking-intake-view" href="' . esc_url($url) . '" data-open="' . esc_attr($s['open_in']) . '" data-posts="' . esc_attr(wp_json_encode(ccdf_bi_view_posts())) . '" class="quick-btn colored hidden ccdf-bi-open" style="'
                . esc_attr(ccdf_qa_style('#475569')) . '" title="Open the Booking Intake board (view only)">📋 BOOKING INTAKE (VIEW ONLY)</a>';
        }
    }

    /** Posts that show the 📋 board button: the posts checked under "Posts with the 📋 BOOKING INTAKE board" (booking access). */
    private static function board_button_posts()
    {
        return ccdf_bi_access_posts();
    }

    public static function enqueue_button()
    {
        if (!wp_script_is('ccdf-booking-intake-button', 'registered')) {
            self::register_assets();
        }
        if (ccdf_bi_page_url() !== '') {
            wp_enqueue_script('ccdf-booking-intake-button');
        }
    }

    // ------------------------------------------------------------------ [ccdf_booking_intake]
    public static function shortcode($atts = array())
    {
        if (!is_user_logged_in()) {
            return self::notice(__('Please log in to use Booking Intake.', 'ccdf-booking-intake'), true);
        }
        $c0 = CCDF_Auth::ctx();
        if ($c0['status'] === 'ok' && empty($c0['is_external']) && !ccdf_bi_on_access_post() && !ccdf_bi_on_view_post()) {
            $cur = ccdf_active_post();
            return self::notice(sprintf(
                /* translators: 1: allowed posts, 2: the user's post */
                __('Booking Intake is only available to officers working: %1$s. %2$s Choose one of those posts on the Shift Log setup screen, then open Booking Intake again.', 'ccdf-booking-intake'),
                implode(', ', array_merge(ccdf_bi_access_posts(), ccdf_bi_view_posts())),
                $cur !== '' ? sprintf(__('Your active post is %s.', 'ccdf-booking-intake'), $cur) : __('You have not chosen a post on the Shift Log yet.', 'ccdf-booking-intake')
            ), false, true);
        }
        if (!ccdf_bi_can_use() && !ccdf_bi_can_view()) {
            return self::notice(CCDF_Auth::ctx()['status'] === 'ok'
                ? __('Your account can only view the Facility Overview.', 'ccdf-booking-intake')
                : CCDF_Auth::message(CCDF_Auth::ctx()));
        }
        $pid = get_the_ID();
        $set = ccdf_bi_settings();
        if ($pid && (int) $set['page_id'] !== (int) $pid && get_post_status($pid) === 'publish') {
            $set['page_id'] = (int) $pid;     // remember where the board lives (for the entry button)
            update_option('ccdf_bi_settings', $set, false);
        }
        if (!wp_style_is('ccdf-booking-intake', 'registered')) {
            self::register_assets();
        }
        $theme = CCDF_Frontend::enqueue_base();
        wp_enqueue_style('ccdf-booking-intake');
        wp_enqueue_script('ccdf-booking-intake');
        $c = CCDF_Auth::ctx();
        wp_add_inline_script('ccdf-booking-intake', 'window.CCDF_BI = ' . wp_json_encode(array(
            'restUrl'  => esc_url_raw(rest_url(self::NS . '/')),
            'nonce'    => wp_create_nonce('wp_rest'),
            'ajaxUrl'  => esc_url_raw(admin_url('admin-ajax.php')),
            'loginUrl' => esc_url_raw(wp_login_url(get_permalink() ?: home_url())),
            'serverMs' => (int) round(microtime(true) * 1000),
            'pdfLib'   => CCDF_BI_URL . 'assets/vendor/pdf-lib.min.js?ver=1.17.1',
            'readOnly' => ccdf_bi_read_only(),
        )) . ';', 'before');
        $is_admin  = ccdf_bi_can_admin();
        $read_only = ccdf_bi_read_only();
        ob_start();
        include CCDF_BI_DIR . 'templates/intake.php';
        return CCDF_Frontend::slot(ccdf_compact_html(ob_get_clean()));
    }

    private static function notice($message, $login = false, $back = false)
    {
        $theme = CCDF_Frontend::enqueue_base();
        $html  = '<div class="ccdf" data-theme="' . esc_attr($theme) . '"><div class="container"><div class="card"><h3>Booking Intake</h3><p>' . esc_html($message) . '</p>';
        if ($login) {
            $html .= '<p><a class="btn" href="' . esc_url(wp_login_url(get_permalink())) . '">Log in</a></p>';
        }
        if ($back) {
            $html .= '<p><a class="btn btn-secondary" href="' . esc_url(CCDF_Frontend::logbook_url()) . '">📝 Back to Shift Log</a></p>';
        }
        return $html . '</div></div></div>';
    }

    // ------------------------------------------------------------------ REST
    public static function routes()
    {
        $use = array(__CLASS__, 'perm_use');
        register_rest_route(self::NS, '/booking-intake', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_list'), 'permission_callback' => array(__CLASS__, 'perm_view')));
        foreach (array('add', 'update', 'reorder', 'clear', 'watch', 'check') as $a) {
            register_rest_route(self::NS, '/booking-intake/' . $a, array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_' . $a),
                'permission_callback' => $a === 'add' ? array(__CLASS__, 'perm_add') : $use));
        }
    }

    /** Adding a person: the intake board's posts, or the posts with the ➕ BOOKING INTAKE pop-up. */
    public static function perm_add()
    {
        if (is_user_logged_in() && ccdf_bi_can_quick_intake()) {
            return true;
        }
        return self::perm_use();
    }

    /** Seeing the board: full-access posts and view-only posts. */
    public static function perm_view()
    {
        if (!is_user_logged_in()) {
            return new WP_Error('ccdf_session', __('Session expired. Please log in again.', 'ccdf-booking-intake'), array('status' => 401));
        }
        return ccdf_bi_can_view() ? true : self::perm_use();
    }

    public static function perm_use()
    {
        if (!is_user_logged_in()) {
            return new WP_Error('ccdf_session', __('Session expired. Please log in again.', 'ccdf-booking-intake'), array('status' => 401));
        }
        if (!ccdf_bi_on_access_post()) {
            return new WP_Error('ccdf_forbidden', __('Booking Intake is only available on these posts: ', 'ccdf-booking-intake') . implode(', ', ccdf_bi_access_posts()) . '.', array('status' => 403));
        }
        return ccdf_bi_can_use() ? true : new WP_Error('ccdf_forbidden', __('You do not have access to Booking Intake.', 'ccdf-booking-intake'), array('status' => 403));
    }

    private static function out($data, $status = 200)
    {
        $r = new WP_REST_Response($data, $status);
        $r->header('Cache-Control', 'no-store');
        return $r;
    }

    /**
     * Same person twice on the board: last name, first name AND inmate number match = refused (hard stop);
     * last and first name match only = a warning the officer must confirm (the request is sent again with
     * confirm_duplicate). Returns the refusal, or null when the entry may go ahead.
     */
    private static function duplicate_check($last, $first, $number, $exclude_id, $confirmed)
    {
        $d = ccdf_bi_duplicates($last, $first, $number, $exclude_id);
        if ($d['exact']) {
            return self::out(array('success' => false, 'code' => 'duplicate_exact',
                'error' => 'Not saved: this person is already on the Booking Intake board with the same name and inmate number: ' . ccdf_bi_duplicate_label($d['exact']) . '. The same person cannot be on the board twice.'), 409);
        }
        if ($d['names'] && !$confirmed) {
            return self::out(array('success' => false, 'code' => 'duplicate_name',
                'error' => 'Someone with the same last and first name is already on the Booking Intake board.',
                'matches' => array_map('ccdf_bi_duplicate_label', $d['names'])), 409);
        }
        return null;
    }

    private static function fail($msg, $status = 422)
    {
        return self::out(array('success' => false, 'error' => $msg), $status);
    }

    private static function text($in, $k, $max)
    {
        $v = isset($in[$k]) && is_string($in[$k]) ? $in[$k] : '';
        $v = trim(preg_replace('/[\r\n\t]+/', ' ', wp_check_invalid_utf8($v)));
        return mb_strlen($v) > $max ? null : $v;
    }

    public static function rest_list()
    {
        $s = ccdf_bi_settings();
        return self::out(array(
            'success'  => true,
            'readOnly' => ccdf_bi_read_only(),
            'serverMs' => (int) round(microtime(true) * 1000),
            'rows'     => ccdf_bi_active_rows(),
            'columns'  => array_map(function ($c) {
                return array('key' => $c['key'], 'label' => $c['label'], 'color' => $c['color'], 'who' => $c['who'], 'canMark' => ccdf_bi_can_mark($c));
            }, ccdf_bi_active_columns()),
            'alerts'   => $s['alerts'],
            'cells'    => array_map(function ($c) { return array('id' => (int) $c->id, 'name' => (string) $c->name, 'color' => (string) $c->color); }, ccdf_bi_cells(true)),
            'cellDefault' => ccdf_bi_cell_default_id(),
            'widths'   => $s['widths'],
            'watch'    => array(
                'enabled' => (int) $s['watch']['enabled'],
                'hours'   => (float) $s['watch']['hours'],
                'sound'   => (int) $s['watch']['sound'],
                'repeat'  => (int) $s['watch']['repeat'],
                'doc'     => ccdf_bi_watch_doc(),
                'check'   => array(
                    'enabled' => (int) $s['watch']['check_enabled'],
                    'min'     => (float) $s['watch']['check_min'],
                    'max'     => (float) $s['watch']['check_max'],
                    'text'    => (string) $s['watch']['check_text'],
                ),
            ),
        ));
    }

    /** A security check was done on a person on watch: records it and picks the next random reminder time. */
    public static function rest_check(WP_REST_Request $req)
    {
        global $wpdb;
        $in  = (array) $req->get_json_params();
        $row = ccdf_bi_get(isset($in['id']) ? (int) $in['id'] : 0);
        if (!$row || $row->status !== 'active') {
            return self::fail('That person is no longer on the intake board. Refresh the page.', 409);
        }
        if (empty($row->watch_at)) {
            return self::fail('The watch log has not been started for this person.');
        }
        $now = current_time('mysql');
        // Two stations answering the same reminder: the second one is told it was already done.
        if (!empty($row->last_check_at) && ccdf_bi_minutes_since($row->last_check_at, $now) < 2 && strtotime($row->next_check_at) > strtotime($now)) {
            return self::out(array('success' => true, 'already' => true, 'row' => ccdf_bi_shape($row)));
        }
        $uid  = (int) CCDF_Auth::ctx()['id'];
        $next = ccdf_bi_next_check_time($now);
        return self::atomic(function () use ($wpdb, $row, $now, $uid, $next) {
            $ok = $wpdb->update(ccdf_bi_table(), array('last_check_at' => $now, 'last_check_by' => $uid, 'next_check_at' => $next),
                array('id' => (int) $row->id, 'status' => 'active'));
            if ($ok === false) {
                return new WP_Error('db', 'Could not save the check. Try again.');
            }
            $res = array('row' => ccdf_bi_shape(ccdf_bi_get((int) $row->id)));
            if (!empty(ccdf_bi_settings()['watch']['check_log'])) {
                $c   = CCDF_Auth::ctx();
                $log = ccdf_bi_write_log(ccdf_bi_block('BOOKING WATCH CHECK', array(
                    'Cell'          => ccdf_bi_row_cell($row)['name'],
                    'Last Name'     => $row->last_name,
                    'First Name'    => $row->first_name,
                    'Inmate Number' => $row->inmate_number,
                    'Check Time'    => mysql2date('m/d/Y Hi', $now),
                    'Checked By'    => ccdf_formal_name($c['wp_user'] ?? null, $c['display_name'] ?? ''),
                )));
                if (is_wp_error($log)) {
                    return $log;
                }
                $res['log_id'] = $log;
            }
            return $res;
        });
    }

    /** Marks that the booking watch log was started for a person (from the 8-hour alert); written to the Booking log. */
    public static function rest_watch(WP_REST_Request $req)
    {
        global $wpdb;
        $in  = (array) $req->get_json_params();
        $row = ccdf_bi_get(isset($in['id']) ? (int) $in['id'] : 0);
        if (!$row || $row->status !== 'active') {
            return self::fail('That person is no longer on the intake board. Refresh the page.', 409);
        }
        if (!empty($row->watch_at)) {
            return self::out(array('success' => true, 'already' => true, 'watch_at' => mysql2date('m/d/Y Hi', $row->watch_at), 'watch_by' => ccdf_bi_user_name((int) $row->watch_by)));
        }
        return self::atomic(function () use ($wpdb, $row) {
            $now = current_time('mysql');
            $uid = (int) CCDF_Auth::ctx()['id'];
            $ok  = $wpdb->query($wpdb->prepare('UPDATE `' . ccdf_bi_table() . "` SET watch_at = %s, watch_by = %d, next_check_at = %s, updated_at = %s, updated_by = %d WHERE id = %d AND status = 'active' AND watch_at IS NULL",
                $now, $uid, ccdf_bi_next_check_time($now), $now, $uid, (int) $row->id));
            if (!$ok) {
                return new WP_Error('db', 'Could not save. Refresh the page and try again.');
            }
            $c   = CCDF_Auth::ctx();
            $log = ccdf_bi_write_log(ccdf_bi_block('BOOKING WATCH LOG STARTED', array(
                'Cell'                => ccdf_bi_row_cell($row)['name'],
                'Last Name'           => $row->last_name,
                'First Name'          => $row->first_name,
                'Inmate Number'       => $row->inmate_number,
                'Inmate Type'         => $row->inmate_type,
                'Sex'                 => $row->sex,
                'Time in System'      => mysql2date('m/d/Y Hi', $row->time_in),
                'Hours in Booking'    => ccdf_bi_fmt_elapsed(ccdf_bi_minutes_since($row->time_in, $now)),
                'Watch Log Started'   => mysql2date('m/d/Y Hi', $now),
                'Started By'          => ccdf_formal_name($c['wp_user'] ?? null, $c['display_name'] ?? ''),
            )));
            return is_wp_error($log) ? $log : array('log_id' => $log, 'watch_at' => mysql2date('m/d/Y Hi', $now), 'watch_by' => ccdf_bi_user_name($uid));
        });
    }

    /** Runs $fn inside a transaction: the board and the shift log change together or not at all. */
    private static function atomic($fn)
    {
        global $wpdb;
        $wpdb->query('START TRANSACTION');
        $res = $fn();
        if (is_wp_error($res)) {
            $wpdb->query('ROLLBACK');
            return self::fail($res->get_error_message(), 500);
        }
        $wpdb->query('COMMIT');
        return self::out(array('success' => true) + (array) $res);
    }

    public static function rest_add(WP_REST_Request $req)
    {
        global $wpdb;
        $in     = (array) $req->get_json_params();
        $last   = self::text($in, 'last_name', 60);
        $first  = self::text($in, 'first_name', 60);
        $number = self::text($in, 'inmate_number', 30);
        $type   = isset($in['inmate_type']) && is_string($in['inmate_type']) ? trim($in['inmate_type']) : '';
        $sex    = isset($in['sex']) && is_string($in['sex']) ? strtoupper(trim($in['sex'])) : '';
        $cell_id = isset($in['cell']) ? (int) $in['cell'] : 0;
        $cellrow = $cell_id ? ccdf_bi_cell($cell_id) : null;
        if ($cell_id && (!$cellrow || !(int) $cellrow->is_active)) {
            return self::fail('That cell is no longer in the list. Refresh the page and choose again.');
        }
        $cell = $cellrow ? (string) $cellrow->name : '';
        if ($last === null || $first === null || $number === null) {
            return self::fail('A field is too long (Last and First Name 60 characters, Inmate Number 30).');
        }
        if ($last === '') {
            return self::fail('Enter the Last Name.');
        }
        if ($first === '') {
            return self::fail('Enter the First Name.');
        }
        if (!in_array($type, ccdf_bi_type_options(), true)) {
            return self::fail('Select the Inmate Type (CCSO, Marshal, ICE or Other).');
        }
        if (!in_array($sex, ccdf_bi_sex_options(), true)) {
            return self::fail('Select the sex (M, F or T).');
        }
        if (($dup = self::duplicate_check($last, $first, $number, 0, !empty($in['confirm_duplicate']))) !== null) {
            return $dup;
        }
        return self::atomic(function () use ($wpdb, $last, $first, $number, $type, $sex, $cell, $cell_id) {
            $t     = ccdf_bi_table();
            $now   = current_time('mysql');
            $flags = array();
            foreach (ccdf_bi_active_columns() as $c) {
                $flags[$c['key']] = false;
            }
            $flags['__cell_id'] = $cell ? $cell_id : 0;   // the person's cell is kept with their record
            $flags['__cell']    = $cell;
            $next = (int) $wpdb->get_var("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM `{$t}` WHERE status = 'active'");
            $ok   = $wpdb->insert($t, array(
                'name' => ccdf_bi_full_name($last, $first), 'last_name' => $last, 'first_name' => $first, 'inmate_number' => $number, 'inmate_type' => $type,
                'sex' => $sex, 'time_in' => $now, 'flags' => wp_json_encode($flags),
                'sort_order' => $next, 'status' => 'active', 'created_by' => (int) CCDF_Auth::ctx()['id'], 'updated_at' => $now,
            ));
            if ($ok === false) {
                return new WP_Error('db', 'Could not add the record: ' . $wpdb->last_error);
            }
            $id    = (int) $wpdb->insert_id;
            $pairs = array('Cell' => $cell, 'Last Name' => $last, 'First Name' => $first, 'Inmate Number' => $number, 'Inmate Type' => $type, 'Sex' => $sex, 'Time in System' => mysql2date('m/d/Y Hi', $now));
            foreach (ccdf_bi_active_columns() as $c) {
                $pairs[$c['label']] = ccdf_bi_flag_blocked($c['key'], $type) ? 'N/A (Marshal)' : 'No';
            }
            $log = ccdf_bi_write_log(ccdf_bi_block('BOOKING INTAKE ADDED', $pairs));
            return is_wp_error($log) ? $log : array('id' => $id, 'log_id' => $log);
        });
    }

    public static function rest_update(WP_REST_Request $req)
    {
        global $wpdb;
        $in    = (array) $req->get_json_params();
        $row   = ccdf_bi_get(isset($in['id']) ? (int) $in['id'] : 0);
        $field = isset($in['field']) && is_string($in['field']) ? $in['field'] : '';
        if ($field === 'ready') {
            $field = 'flag:ready';   // 1.0-1.3 pages
        }
        if (!$row || $row->status !== 'active') {
            return self::fail('That person is no longer on the intake board. Refresh the page.', 409);
        }
        $flags   = json_decode((string) $row->flags, true);
        $flags   = is_array($flags) ? $flags : array();
        $update  = array();
        $changes = array();   // label => array(old, new)
        $texts   = array('last_name' => array('Last Name', 60, true), 'first_name' => array('First Name', 60, true), 'inmate_number' => array('Inmate Number', 30, false));
        if (isset($texts[$field])) {
            list($label, $max, $required) = $texts[$field];
            $val = self::text($in, 'value', $max);
            if ($val === null) {
                return self::fail("{$label} is too long ({$max} characters maximum).");
            }
            if ($required && $val === '') {
                return self::fail("Enter the {$label}.");
            }
            $nl = $field === 'last_name' ? $val : (string) $row->last_name;
            $nf = $field === 'first_name' ? $val : (string) $row->first_name;
            $nn = $field === 'inmate_number' ? $val : (string) $row->inmate_number;
            if (($dup = self::duplicate_check($nl, $nf, $nn, (int) $row->id, !empty($in['confirm_duplicate']))) !== null) {
                return $dup;
            }
            $changes[$label] = array((string) $row->$field, $val);
            $update[$field]  = $val;
            if ($field !== 'inmate_number') {
                $update['name'] = ccdf_bi_full_name($field === 'last_name' ? $val : $row->last_name, $field === 'first_name' ? $val : $row->first_name);
            }
        } elseif ($field === 'cell') {
            $old  = ccdf_bi_row_cell($row);
            $id   = isset($in['value']) ? (int) $in['value'] : 0;
            $cell = $id ? ccdf_bi_cell($id) : null;
            if ($id && $id !== (int) $old['id'] && (!$cell || !(int) $cell->is_active)) {
                return self::fail('That cell is no longer in the list. Refresh the page and choose again.');
            }
            $name = $id ? ($cell ? (string) $cell->name : $old['name']) : '';
            $changes['Cell']    = array($old['name'], $name);
            $flags['__cell_id'] = $id;
            $flags['__cell']    = $name;
            $update['flags']    = wp_json_encode($flags);
        } elseif ($field === 'sex') {
            $val = isset($in['value']) && is_string($in['value']) ? strtoupper(trim($in['value'])) : '';
            if (!in_array($val, ccdf_bi_sex_options(), true)) {
                return self::fail('Select the sex (M, F or T).');
            }
            $changes['Sex'] = array($row->sex, $val);
            $update['sex']  = $val;
        } elseif ($field === 'inmate_type') {
            $val = isset($in['value']) && is_string($in['value']) ? trim($in['value']) : '';
            if (!in_array($val, ccdf_bi_type_options(), true)) {
                return self::fail('Select the Inmate Type (CCSO, Marshal, ICE or Other).');
            }
            $changes['Inmate Type'] = array((string) $row->inmate_type, $val);
            $update['inmate_type']  = $val;
            // Marshal inmates: CCSO Prints does not apply, so clear it.
            foreach (ccdf_bi_active_columns() as $c) {
                if (ccdf_bi_flag_blocked($c['key'], $val) && !empty($flags[$c['key']])) {
                    $flags[$c['key']] = false;
                    $changes[$c['label']] = array('Yes', 'No');
                    $update['flags'] = wp_json_encode($flags);
                }
            }
        } elseif (strpos($field, 'flag:') === 0) {
            $key  = substr($field, 5);
            $cols = ccdf_bi_active_columns();
            $col  = null;
            foreach ($cols as $c) {
                if ($c['key'] === $key) {
                    $col = $c;
                }
            }
            if (!$col) {
                return self::fail('That check box is no longer in use. Refresh the page.', 409);
            }
            if (!ccdf_bi_can_mark($col)) {
                return self::fail('Only a supervisor can change "' . $col['label'] . '".', 403);
            }
            if (!empty($in['value']) && ccdf_bi_flag_blocked($key, (string) $row->inmate_type)) {
                return self::fail('"' . $col['label'] . '" does not apply to Marshal inmates.', 422);
            }
            $val = !empty($in['value']);
            $changes[$col['label']] = array(!empty($flags[$key]) ? 'Yes' : 'No', $val ? 'Yes' : 'No');
            $flags[$key] = $val;
            // Either/or: checking a box clears the others in its group (e.g. Ready for Release / Ready for Housing).
            if ($val && $col['group'] !== '') {
                foreach ($cols as $c) {
                    if ($c['key'] !== $key && $c['group'] === $col['group'] && !empty($flags[$c['key']])) {
                        if (!ccdf_bi_can_mark($c)) {
                            return self::fail('"' . $c['label'] . '" is checked and only a supervisor can change it, so "' . $col['label'] . '" cannot be checked.', 403);
                        }
                        $flags[$c['key']] = false;
                        $changes[$c['label']] = array('Yes', 'No');
                    }
                }
            }
            $update['flags'] = wp_json_encode($flags);
        } else {
            return self::fail('Unknown field.', 400);
        }
        $changes = array_filter($changes, function ($ch) { return (string) $ch[0] !== (string) $ch[1]; });
        if (!$changes) {
            return self::out(array('success' => true, 'unchanged' => true, 'flags' => $flags));
        }
        return self::atomic(function () use ($wpdb, $row, $update, $changes, $flags) {
            $update['updated_by'] = (int) CCDF_Auth::ctx()['id'];
            $update['updated_at'] = current_time('mysql');
            if ($wpdb->update(ccdf_bi_table(), $update, array('id' => (int) $row->id)) === false) {
                return new WP_Error('db', 'Could not save the change: ' . $wpdb->last_error);
            }
            list($st, $st_text) = ccdf_bi_time_status($row, $flags);
            $pairs = array(
                'Cell'           => ccdf_bi_row_cell($flags)['name'],
                'Inmate Name'    => $update['name'] ?? $row->name,
                'Inmate Number'  => $update['inmate_number'] ?? $row->inmate_number,
                'Inmate Type'    => $update['inmate_type'] ?? $row->inmate_type,
                'Time in System' => mysql2date('m/d/Y Hi', $row->time_in) . ' (' . ccdf_bi_fmt_elapsed(ccdf_bi_minutes_since($row->time_in)) . ')',
            );
            if ($st !== '') {
                $pairs['Time Status'] = $st_text;
            }
            $prev = array();
            foreach ($changes as $label => $ch) {
                if (!in_array($label, array('Cell', 'Inmate Number', 'Inmate Type'), true)) {
                    $pairs[$label] = $ch[1];
                }
                $prev[] = $label . ': ' . ($ch[0] === '' ? '(blank)' : $ch[0]);
            }
            $pairs['Previous'] = implode('; ', $prev);
            $title = 'BOOKING INTAKE UPDATE' . ($st === 'over' ? ' - OVER TIME LIMIT' : ($st === 'warn' ? ' - TIME WARNING' : ''));
            $log   = ccdf_bi_write_log(ccdf_bi_block($title, $pairs));
            return is_wp_error($log) ? $log : array('log_id' => $log, 'flags' => $flags);
        });
    }

    public static function rest_reorder(WP_REST_Request $req)
    {
        global $wpdb;
        $ids = (array) $req->get_param('order');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids || count($ids) > 500) {
            return self::fail('Invalid order.', 400);
        }
        $t = ccdf_bi_table();
        $wpdb->query('START TRANSACTION');
        foreach ($ids as $i => $id) {
            $wpdb->update($t, array('sort_order' => $i + 1), array('id' => $id, 'status' => 'active'));
        }
        $wpdb->query('COMMIT');
        return self::out(array('success' => true));
    }

    public static function clear_outcomes()
    {
        return array('Released', 'Transferred', 'Housed', 'Entered in error', 'Other');
    }

    public static function rest_clear(WP_REST_Request $req)
    {
        global $wpdb;
        $in      = (array) $req->get_json_params();
        $row     = ccdf_bi_get(isset($in['id']) ? (int) $in['id'] : 0);
        $outcome = isset($in['outcome']) && is_string($in['outcome']) ? trim($in['outcome']) : '';
        $remarks = self::text($in, 'remarks', 500);
        if (!$row || $row->status !== 'active') {
            return self::fail('That person is no longer on the intake board. Refresh the page.', 409);
        }
        if (!in_array($outcome, self::clear_outcomes(), true)) {
            return self::fail('Select how the person left intake.');
        }
        if ($remarks === null) {
            return self::fail('Remarks are too long (500 characters maximum).');
        }
        if (in_array($outcome, array('Other', 'Entered in error'), true) && $remarks === '') {
            return self::fail('Enter remarks for "' . $outcome . '".');
        }
        return self::atomic(function () use ($wpdb, $row, $outcome, $remarks) {
            $now = current_time('mysql');
            $ok  = $wpdb->update(ccdf_bi_table(), array(
                'status' => 'cleared', 'cleared_at' => $now, 'cleared_by' => (int) CCDF_Auth::ctx()['id'],
                'outcome' => $outcome, 'remarks' => $remarks, 'updated_at' => $now,
            ), array('id' => (int) $row->id, 'status' => 'active'));
            if (!$ok) {
                return new WP_Error('db', 'Could not clear the record.');
            }
            $flags = json_decode((string) $row->flags, true);
            $flags = is_array($flags) ? $flags : array();
            $pairs = array(
                'Cell'                 => ccdf_bi_row_cell($row)['name'],
                'Last Name'            => $row->last_name,
                'First Name'           => $row->first_name,
                'Inmate Number'        => $row->inmate_number,
                'Inmate Type'          => $row->inmate_type,
                'Sex'                  => $row->sex,
                'Time in System'       => mysql2date('m/d/Y Hi', $row->time_in),
                'Time Out'             => mysql2date('m/d/Y Hi', $now),
                'Total Time in System' => ccdf_bi_fmt_elapsed(ccdf_bi_minutes_since($row->time_in, $now)),
            );
            foreach (ccdf_bi_active_columns() as $c) {
                $pairs[$c['label']] = !empty($flags[$c['key']]) ? 'Yes' : 'No';
            }
            if (!empty($row->last_check_at)) {
                $pairs['Last Security Check'] = mysql2date('m/d/Y Hi', $row->last_check_at) . (ccdf_bi_user_name((int) $row->last_check_by) ? ' by ' . ccdf_bi_user_name((int) $row->last_check_by) : '');
            }
            if (!empty($row->watch_at)) {
                $pairs['Watch Log Started'] = mysql2date('m/d/Y Hi', $row->watch_at) . (ccdf_bi_user_name((int) $row->watch_by) ? ' by ' . ccdf_bi_user_name((int) $row->watch_by) : '');
            }
            $pairs['Outcome'] = $outcome;
            if ($remarks !== '') {
                $pairs['Remarks'] = $remarks;
            }
            list($st, $st_text) = ccdf_bi_time_status($row, $flags, $now);
            if ($st !== '') {
                $pairs = array_slice($pairs, 0, 9, true) + array('Time Status' => $st_text) + array_slice($pairs, 9, null, true);
            }
            $title = 'BOOKING INTAKE CLEARED' . ($st === 'over' ? ' - OVER TIME LIMIT' : ($st === 'warn' ? ' - TIME WARNING' : ''));
            $log   = ccdf_bi_write_log(ccdf_bi_block($title, $pairs));
            return is_wp_error($log) ? $log : array('log_id' => $log);
        });
    }

    // ------------------------------------------------------------------ admin panel (WordPress Administrators)
    public static function menu()
    {
        // Shortcut in the WordPress menu; the settings live in the logbook's Admin Panel.
        add_submenu_page('ccdf-logbook', 'Booking Intake', 'Booking Intake', 'manage_options', 'admin.php?page=ccdf-logbook&ccdf_s=booking');
    }

    /** Admin Panel section "Booking Intake" (WordPress Administrators only). */
    public static function admin_section($sections)
    {
        $sections['booking'] = array(
            'label'    => '📋 Booking Intake',
            'render'   => array(__CLASS__, 'render_settings'),
            'save'     => array(__CLASS__, 'save_settings'),
            'lb_admin' => false,
        );
        return $sections;
    }

    /** Saves the Booking Intake settings. Returns true or an error message. */
    public static function save_settings()
    {
        if (!ccdf_bi_can_admin()) {
            return 'Only a site administrator or logbook Admin can change the Booking Intake settings.';
        }
        $before = ccdf_bi_settings();
        $cols   = array();
        $keys   = array();
        foreach ((array) ($_POST['col'] ?? array()) as $c) {
            $c     = (array) $c;
            $label = mb_substr(sanitize_text_field(wp_unslash((string) ($c['label'] ?? ''))), 0, 40);
            if ($label === '' || !empty($c['deleted'])) {
                continue;
            }
            $key = sanitize_key((string) ($c['key'] ?? ''));
            if ($key === '') {
                $key = sanitize_key(str_replace(' ', '_', strtolower($label)));
            }
            $base = $key !== '' ? $key : 'col';
            for ($n = 2; $key === '' || isset($keys[$key]); $n++) {
                $key = $base . '_' . $n;
            }
            $keys[$key] = true;
            $cols[] = array(
                'key'    => $key,
                'label'  => $label,
                'active' => !empty($c['active']) ? 1 : 0,
                'color'  => !empty($c['use_color']) ? strtolower((string) sanitize_hex_color(wp_unslash((string) ($c['color'] ?? '')))) : '',
                'who'    => ($c['who'] ?? '') === 'supervisors' ? 'supervisors' : 'all',
                'group'  => mb_substr(sanitize_text_field(wp_unslash((string) ($c['group'] ?? ''))), 0, 30),
                'order'  => (int) ($c['order'] ?? 0),
            );
        }
        if (!$cols) {
            return 'Keep at least one check box.';
        }
        usort($cols, function ($a, $b) { return $a['order'] <=> $b['order']; });
        foreach ($cols as &$c) {
            unset($c['order']);
        }
        unset($c);
        $hex = function ($k, $def) {
            return strtolower(sanitize_hex_color(wp_unslash((string) ($_POST[$k] ?? ''))) ?: $def);
        };
        $hrs = function ($k, $def) {
            $v = isset($_POST[$k]) ? (float) $_POST[$k] : $def;
            return max(0.25, min(72, round($v, 2)));
        };
        $new = array(
            'cols_v'   => 2,
            'page_id'  => max(0, (int) ($_POST['page_id'] ?? 0)),
            'post'     => sanitize_text_field(wp_unslash((string) ($_POST['post'] ?? ''))),
            'access_posts' => array_values(array_unique(array_filter(array_map(function ($p) {
                return sanitize_text_field(wp_unslash((string) $p));
            }, (array) ($_POST['access_posts'] ?? array()))))),
            'view_posts' => array_values(array_unique(array_filter(array_map(function ($p) {
                return sanitize_text_field(wp_unslash((string) $p));
            }, (array) ($_POST['view_posts'] ?? array()))))),
            'category' => sanitize_text_field(wp_unslash((string) ($_POST['category'] ?? ''))) ?: 'BOOKING INTAKE',
            'columns'  => $cols,
            'open_in'     => in_array($_POST['open_in'] ?? '', array('tab', 'window', 'same'), true) ? $_POST['open_in'] : 'tab',
            'widths'      => array_map(function ($k) {
                $v = (int) ($_POST['width'][$k] ?? 0);
                return $v > 0 ? max(24, min(400, $v)) : 0;
            }, array_combine(array_keys(ccdf_bi_width_columns()), array_keys(ccdf_bi_width_columns()))),
            'alerts'   => array(
                'juvenile_key' => 'juvenile',   // the built-in Juvenile check box (it can be renamed or reordered)
                'trans_color'  => $hex('trans_color', '#d8b4fe'),
                'warn_color'   => $hex('warn_color', '#fde68a'),
                'over_color'   => $hex('over_color', '#fca5a5'),
                'adult_warn'   => $hrs('adult_warn', 7),
                'adult_over'   => $hrs('adult_over', 8),
                'juv_warn'     => $hrs('juv_warn', 5),
                'juv_over'     => $hrs('juv_over', 6),
            ),
        );
        // Booking watch log alert + the form to print (uploaded PDF, a PDF already in the Media Library, or a link).
        $src = in_array($_POST['watch_doc_source'] ?? '', array('builtin', 'none', 'media', 'url'), true) ? $_POST['watch_doc_source'] : 'builtin';
        $new['watch'] = array(
            'enabled'    => !empty($_POST['watch_enabled']) ? 1 : 0,
            'hours'      => $hrs('watch_hours', 8),
            'sound'      => !empty($_POST['watch_sound']) ? 1 : 0,
            'repeat'     => max(1, min(60, (int) ($_POST['watch_repeat'] ?? 5))),
            'doc_source' => $src,
            'doc_id'     => max(0, (int) ($_POST['watch_doc_id'] ?? 0)),
            'doc_url'    => esc_url_raw(trim(wp_unslash((string) ($_POST['watch_doc_url'] ?? ''))), array('http', 'https')),
            'check_enabled' => !empty($_POST['check_enabled']) ? 1 : 0,
            'check_min'     => max(1, min(60, (float) ($_POST['check_min'] ?? 11))),
            'check_max'     => max(1, min(60, (float) ($_POST['check_max'] ?? 15))),
            'check_text'    => mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['check_text'] ?? ''))), 0, 300)
                ?: 'According to FMJS, the inmate check must be conducted every 15 minutes at random intervals.',
            'check_log'     => !empty($_POST['check_log']) ? 1 : 0,
        );
        if ($new['watch']['check_max'] < $new['watch']['check_min']) {
            return 'Security check reminders: the longest time cannot be less than the shortest time.';
        }
        if (!empty($_FILES['watch_doc_file']['name'])) {
            $up = self::upload_watch_pdf();
            if (is_string($up)) {
                return $up;
            }
            $new['watch']['doc_source'] = 'media';
            $new['watch']['doc_id']     = $up;
        }
        if ($new['watch']['doc_source'] === 'media' && (!$new['watch']['doc_id'] || get_post_mime_type($new['watch']['doc_id']) !== 'application/pdf')) {
            return 'Choose a PDF for the Booking Watch Log, upload one, or pick another option.';
        }
        if ($new['watch']['doc_source'] === 'url' && $new['watch']['doc_url'] === '') {
            return 'Enter the web address of the Booking Watch Log (starting with https://).';
        }
        $cells = self::parse_cells();
        if (is_string($cells)) {
            return $cells;
        }
        if ($new['alerts']['adult_over'] < $new['alerts']['adult_warn']) {
            return 'Adults: the red limit cannot be less than the yellow limit.';
        }
        if ($new['alerts']['juv_over'] < $new['alerts']['juv_warn']) {
            return 'Juveniles: the red limit cannot be less than the yellow limit.';
        }
        update_option('ccdf_bi_settings', $new, false);
        // Posts with the ➕ BOOKING INTAKE pop-up button.
        ccdf_bi_set_quick_posts(array_map(function ($p) {
            return sanitize_text_field(wp_unslash((string) $p));
        }, (array) ($_POST['intake_posts'] ?? array())));
        $cell_audit = self::save_cells($cells);
        ccdf_bi_install();   // makes sure the chosen log category exists
        ccdf_audit('booking_intake_settings', 'settings', null, array('before' => $before, 'after' => $new, 'cells' => $cell_audit));
        return true;
    }

    /** Reads the Cells editor rows from the form. Returns a list of rows or an error message. */
    private static function parse_cells()
    {
        $rows  = array();
        $seen  = array();
        $def   = (string) ($_POST['cell_default'] ?? '');
        foreach ((array) ($_POST['cell'] ?? array()) as $i => $c) {
            $c    = (array) $c;
            $id   = max(0, (int) ($c['id'] ?? 0));
            $name = mb_substr(sanitize_text_field(wp_unslash((string) ($c['label'] ?? ''))), 0, 40);
            if (!empty($c['deleted'])) {
                if ($id) {
                    $rows[] = array('id' => $id, 'delete' => true);
                }
                continue;
            }
            if ($name === '') {
                if ($id) {
                    return 'A cell cannot have a blank name (use Remove to take it off the list).';
                }
                continue;   // an empty new row
            }
            $k = strtolower($name);
            if (isset($seen[$k])) {
                return 'The cell "' . $name . '" is in the list twice.';
            }
            $seen[$k] = true;
            $rows[] = array(
                'id'       => $id,
                'name'     => $name,
                'color'    => !empty($c['use_color']) ? strtolower((string) sanitize_hex_color(wp_unslash((string) ($c['color'] ?? '')))) : '',
                'active'   => !empty($c['active']) ? 1 : 0,
                'default'  => (string) $i === $def ? 1 : 0,
                'order'    => (int) ($c['order'] ?? 0),
            );
        }
        return $rows;
    }

    /** Writes the Cells editor rows to the cells table (add, change, remove). Returns a short audit summary. */
    private static function save_cells($rows)
    {
        $before = array_map(function ($c) { return $c->name; }, ccdf_bi_cells());
        $keep   = array_values(array_filter($rows, function ($r) { return empty($r['delete']); }));
        $del    = array_values(array_map(function ($r) { return (int) $r['id']; }, array_filter($rows, function ($r) { return !empty($r['delete']); })));
        $note   = ccdf_bi_cells_write($keep, $del);
        if ($note !== '') {
            set_transient('ccdf_bi_cells_notice', $note, 10 * MINUTE_IN_SECONDS);
        }
        return array('before' => $before, 'after' => array_map(function ($c) { return $c->name; }, ccdf_bi_cells()), 'store' => ccdf_bi_cells_mode());
    }

    /** One row of the Cells editor (also the template for "Add cell"). */
    private static function cell_row($i, $c)
    {
        $n = 'cell[' . $i . ']';
        $color = (string) ($c->color ?? '');
        ob_start();
        ?>
        <tr class="bi-col-row">
          <td class="bi-col-drag" title="Drag to change the order">&#x283F;<input type="hidden" name="<?php echo esc_attr($n); ?>[order]" value="<?php echo esc_attr($i); ?>" class="bi-col-order"><input type="hidden" name="<?php echo esc_attr($n); ?>[id]" value="<?php echo (int) ($c->id ?? 0); ?>"><input type="hidden" name="<?php echo esc_attr($n); ?>[deleted]" value="" class="bi-col-deleted"></td>
          <td><input type="text" name="<?php echo esc_attr($n); ?>[label]" maxlength="40" value="<?php echo esc_attr((string) ($c->name ?? '')); ?>" placeholder="Cell or location" aria-label="Cell name" class="bi-col-label"></td>
          <td class="bi-col-color">
            <label class="check"><input type="checkbox" name="<?php echo esc_attr($n); ?>[use_color]" value="1"<?php checked($color !== ''); ?> class="bi-col-usecolor"> Color</label>
            <input type="color" name="<?php echo esc_attr($n); ?>[color]" value="<?php echo esc_attr($color !== '' ? $color : '#fef08a'); ?>" aria-label="Cell color"<?php echo $color === '' ? ' disabled' : ''; ?>>
          </td>
          <td style="text-align:center;"><input type="radio" name="cell_default" value="<?php echo esc_attr($i); ?>"<?php checked(!empty($c->is_default)); ?> aria-label="Default cell"></td>
          <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[active]" value="1"<?php checked(!isset($c->is_active) || (int) $c->is_active === 1); ?> aria-label="Show"></td>
          <td class="bi-col-btns"><button type="button" class="btn-move" data-bi-move="up" title="Move up" aria-label="Move up">&#9650;</button><button type="button" class="btn-move" data-bi-move="down" title="Move down" aria-label="Move down">&#9660;</button><button type="button" class="btn-danger btn-small" data-bi-delete title="Remove">Remove</button></td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** Puts an uploaded PDF in the Media Library. Returns the attachment id or an error message. */
    private static function upload_watch_pdf()
    {
        if (!current_user_can('upload_files')) {
            return 'Your account cannot upload files.';
        }
        $f = $_FILES['watch_doc_file'];
        if (!empty($f['error'])) {
            return $f['error'] == UPLOAD_ERR_INI_SIZE || $f['error'] == UPLOAD_ERR_FORM_SIZE
                ? 'That PDF is larger than this site allows (' . size_format(wp_max_upload_size()) . ' maximum).'
                : 'The PDF could not be uploaded (error ' . (int) $f['error'] . '). Try again.';
        }
        $check = wp_check_filetype_and_ext($f['tmp_name'], $f['name'], array('pdf' => 'application/pdf'));
        if (($check['type'] ?? '') !== 'application/pdf') {
            return 'The Booking Watch Log must be a PDF file.';
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $id = media_handle_upload('watch_doc_file', 0, array('post_title' => 'Booking Watch Log'), array('test_form' => false, 'mimes' => array('pdf' => 'application/pdf')));
        if (is_wp_error($id)) {
            return 'The PDF could not be saved: ' . $id->get_error_message();
        }
        return (int) $id;
    }

    /** One editable row of the check-box list (also used as the template for "Add check box"). */
    private static function column_row($i, $c)
    {
        $n = 'col[' . $i . ']';
        ob_start();
        ?>
        <tr class="bi-col-row">
          <td class="bi-col-drag" title="Drag to change the order">&#x283F;<input type="hidden" name="<?php echo esc_attr($n); ?>[order]" value="<?php echo esc_attr($i); ?>" class="bi-col-order"><input type="hidden" name="<?php echo esc_attr($n); ?>[key]" value="<?php echo esc_attr($c['key']); ?>"><input type="hidden" name="<?php echo esc_attr($n); ?>[deleted]" value="" class="bi-col-deleted"></td>
          <td><input type="text" name="<?php echo esc_attr($n); ?>[label]" maxlength="40" value="<?php echo esc_attr($c['label']); ?>" placeholder="Check box label" aria-label="Check box label" class="bi-col-label"></td>
          <td class="bi-col-color">
            <label class="check"><input type="checkbox" name="<?php echo esc_attr($n); ?>[use_color]" value="1"<?php checked($c['color'] !== ''); ?> class="bi-col-usecolor"> Color row</label>
            <input type="color" name="<?php echo esc_attr($n); ?>[color]" value="<?php echo esc_attr($c['color'] !== '' ? $c['color'] : '#bfdbfe'); ?>" aria-label="Row color"<?php echo $c['color'] === '' ? ' disabled' : ''; ?>>
          </td>
          <td>
            <select name="<?php echo esc_attr($n); ?>[who]" aria-label="Who can check it">
              <option value="all"<?php selected($c['who'], 'all'); ?>>Anyone who uses the intake board</option>
              <option value="supervisors"<?php selected($c['who'], 'supervisors'); ?>>Supervisors</option>
            </select>
          </td>
          <td><input type="text" name="<?php echo esc_attr($n); ?>[group]" maxlength="30" value="<?php echo esc_attr($c['group'] ?? ''); ?>" placeholder="(none)" aria-label="Either/or group" class="bi-col-group"></td>
          <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[active]" value="1"<?php checked(!empty($c['active'])); ?> aria-label="Show"></td>
          <td class="bi-col-btns"><button type="button" class="btn-move" data-bi-move="up" title="Move up" aria-label="Move up">&#9650;</button><button type="button" class="btn-move" data-bi-move="down" title="Move down" aria-label="Move down">&#9660;</button><button type="button" class="btn-danger btn-small" data-bi-delete title="Remove">Remove</button></td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** Admin Panel section markup. */
    public static function render_settings()
    {
        global $wpdb;
        $s     = ccdf_bi_settings();
        $al    = $s['alerts'];
        $posts = (array) $wpdb->get_col("SELECT unit_name FROM `" . CCDF_DB::t('post') . "` WHERE is_active = 1 ORDER BY category ASC, sort_order ASC");
        $cats  = (array) $wpdb->get_col("SELECT category_name FROM `" . CCDF_DB::t('log_categories') . "` WHERE is_active = 1 ORDER BY sort_order ASC");
        $url   = ccdf_bi_page_url();
        $cols  = $s['columns'];
        $hrs   = function ($name, $val) {
            return '<input type="number" name="' . esc_attr($name) . '" step="0.25" min="0.25" max="72" value="' . esc_attr($val) . '" class="bi-hours">';
        };
        wp_enqueue_script('ccdf-bi-admin', CCDF_BI_URL . 'assets/admin-columns.js', array(), CCDF_BI_VERSION, true);
        ?>
        <div class="card">
          <h3>📋 Booking Intake</h3>
          <?php $schema = (string) get_option('ccdf_bi_schema_error', ''); if ($schema !== ''): ?>
            <div class="alert alert-error" role="alert"><strong>Database update not finished.</strong> <?php echo esc_html($schema); ?> The plugin tries again every 10 minutes. If this stays, the website's database user may need permission to change tables (ALTER) — your web host can check.</div>
          <?php endif; ?>
          <p class="muted">The intake board keeps its rows in its own table. Every addition, change and clearing is also written to the shift log of the Booking post. These settings are for site administrators and logbook Admins.<?php if ($url): ?> <a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">Open the intake board</a><?php endif; ?></p>
          <form method="post" action="<?php echo esc_url(CCDF_Admin::url(array('ccdf_s' => 'booking'))); ?>" class="addon-settings" id="bi-settings-form" enctype="multipart/form-data">
            <?php CCDF_Admin::hidden('booking', 'save'); ?>
            <div class="grid-2">
              <div class="form-group">
                <label for="bi_page_id">Intake page (holds <code>[ccdf_booking_intake]</code>)</label>
                <?php wp_dropdown_pages(array('name' => 'page_id', 'id' => 'bi_page_id', 'selected' => (int) $s['page_id'], 'show_option_none' => '— Not set —', 'option_none_value' => '0')); ?>
              </div>
              <div class="form-group">
                <label for="bi_post">Log intake changes on (post)</label>
                <select name="post" id="bi_post"><option value="">Automatic (<?php echo esc_html(ccdf_bi_booking_post()); ?>)</option>
                  <?php foreach ($posts as $p): ?><option value="<?php echo esc_attr($p); ?>"<?php selected($s['post'], $p); ?>><?php echo esc_html($p); ?></option><?php endforeach; ?>
                </select>
                <small class="muted">Every addition, change and clearing is written to this post's shift log.</small>
              </div>
              <div class="form-group">
                <span class="field-label">Posts with the 📋 BOOKING INTAKE board</span>
                <style>.ccdf .bi-access-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:2px 12px;max-height:260px;overflow-y:auto;padding:6px 8px;border:1px solid var(--border);border-radius:6px}.ccdf .bi-access-list .check{font-weight:400;margin:2px 0}</style>
                <div class="bi-access-list">
                  <?php $acc = ccdf_bi_access_posts(); foreach ($posts as $p): ?>
                    <label class="check"><input type="checkbox" name="access_posts[]" value="<?php echo esc_attr($p); ?>"<?php checked(in_array($p, $acc, true)); ?>> <?php echo esc_html($p); ?></label>
                  <?php endforeach; ?>
                </div>
                <small class="muted">Officers assigned to a checked post see the 📋 BOOKING INTAKE button on their Shift Log Entry screen and can open the full intake board. None checked = the post above only. The board is refused to anyone working another post (Site administrators always have access).</small>
              </div>
              <div class="form-group">
                <span class="field-label">Posts with the 📋 BOOKING INTAKE board — view only</span>
                <div class="bi-access-list">
                  <?php $vacc = (array) ($s['view_posts'] ?? array()); foreach ($posts as $p): ?>
                    <label class="check"><input type="checkbox" name="view_posts[]" value="<?php echo esc_attr($p); ?>"<?php checked(in_array($p, $vacc, true)); ?>> <?php echo esc_html($p); ?></label>
                  <?php endforeach; ?>
                </div>
                <small class="muted">Officers assigned to a checked post see a 📋 BOOKING INTAKE (VIEW ONLY) button. It opens the same board, read-only: they can see, refresh and print it, but cannot add, change, reorder or clear anyone, and get no watch log or security check pop-ups. A post checked under the full board above keeps full access.</small>
              </div>
              <div class="form-group">
                <span class="field-label">Posts with the ➕ BOOKING INTAKE pop-up button</span>
                <div class="bi-access-list">
                  <?php $iacc = ccdf_bi_quick_posts(); foreach ($posts as $p): ?>
                    <label class="check"><input type="checkbox" name="intake_posts[]" value="<?php echo esc_attr($p); ?>"<?php checked(in_array($p, $iacc, true)); ?>> <?php echo esc_html($p); ?></label>
                  <?php endforeach; ?>
                </div>
                <small class="muted">Officers assigned to a checked post see the ➕ BOOKING INTAKE button on their Shift Log Entry screen. It opens a pop-up to add a person (Cell, Last Name, First Name, Inmate Number, Inmate Type, Sex) without opening the board. None checked = no pop-up button. A post can have both buttons, one or neither.</small>
              </div>
              <div class="form-group">
                <label for="bi_category">Log category</label>
                <select name="category" id="bi_category">
                  <?php foreach (array_unique(array_merge(array($s['category']), $cats)) as $cat): ?><option value="<?php echo esc_attr($cat); ?>"<?php selected($s['category'], $cat); ?>><?php echo esc_html($cat); ?></option><?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="grid-2">
              <div class="form-group">
                <span class="field-label">Cells / locations</span>
                <small class="muted">The Cell dropdown (first column on the board) is set in the <a href="#bi-cells-head">Cells</a> list below.</small>
              </div>
              <div class="form-group">
                <span class="field-label">BOOKING INTAKE button (Shift Log Entry screen)</span>
                <label class="check"><input type="radio" name="open_in" value="tab"<?php checked($s['open_in'], 'tab'); ?>> Open the board in a new tab</label>
                <label class="check"><input type="radio" name="open_in" value="window"<?php checked($s['open_in'], 'window'); ?>> Open the board in a new window</label>
                <label class="check"><input type="radio" name="open_in" value="same"<?php checked($s['open_in'], 'same'); ?>> Open the board in the same tab (replaces the Shift Log)</label>
                <small class="muted">A new tab or window keeps the Shift Log open beside the board; clicking the button again goes back to the same board tab or window instead of opening another.</small>
              </div>
            </div>

            <div class="bi-cols-head" id="bi-cells-head">
              <h4>Cells</h4>
              <button type="button" id="bi-add-cell" class="btn-secondary btn-small">➕ Add cell</button>
            </div>
            <p class="muted">The choices in the Cell dropdown, top to bottom. Drag ⠿ (or use ▲ ▼) to change the order. "Color" shades that cell's box on the board. "Default" is already selected when someone is added. "Show" off hides a cell from the dropdown without removing it. Renaming a cell renames it for everyone assigned to it; removing one keeps the name on people already assigned to it. Changes take effect when you save.</p>
            <div class="table-wrap"><table class="addon-cols">
              <thead><tr><th style="width:36px;"></th><th>Cell / location</th><th style="width:170px;">Color</th><th style="width:80px;">Default</th><th style="width:60px;">Show</th><th style="width:190px;"></th></tr></thead>
              <tbody id="bi-cells-body" data-what="cell">
              <?php foreach (ccdf_bi_cells() as $i => $c) { echo self::cell_row($i, $c); } // escaped in cell_row ?>
              </tbody>
            </table></div>
            <p style="margin:6px 0 4px;"><label class="check" style="display:inline-flex;"><input type="radio" name="cell_default" value=""<?php checked(ccdf_bi_cell_default_id(), 0); ?>> No default cell (officers choose each time)</label></p>
            <?php $note = get_transient('ccdf_bi_cells_notice'); if ($note) { delete_transient('ccdf_bi_cells_notice'); } ?>
            <?php if ($note): ?><div class="alert alert-error" role="alert"><?php echo esc_html($note); ?></div><?php endif; ?>
            <p class="muted bi-cells-store" style="margin:0 0 18px;font-size:12px;">
              <?php if (ccdf_bi_cells_mode() === 'table'): ?>
                Saved in the database table <code><?php echo esc_html(ccdf_bi_cells_table()); ?></code> (<?php echo count(ccdf_bi_cells()); ?> cells).
              <?php else: ?>
                Saved with the Booking Intake settings (<?php echo count(ccdf_bi_cells()); ?> cells), because this site's database would not let the plugin use the cells table. Reason: <?php echo esc_html((string) get_option('ccdf_bi_cells_error', 'unknown')); ?>
              <?php endif; ?>
            </p>
            <template id="bi-cell-template"><?php echo self::cell_row('__I__', (object) array('id' => 0, 'name' => '', 'color' => '', 'is_active' => 1, 'is_default' => 0)); // escaped ?></template>

            <div class="bi-cols-head">
              <h4>Check boxes on each row</h4>
              <button type="button" id="bi-add-col" class="btn-secondary btn-small">➕ Add check box</button>
            </div>
            <p class="muted">Drag ⠿ (or use ▲ ▼) to put them in any order; they show left to right on the board in this order. "Color row" turns the whole row that color when the box is checked. "Show" off hides a check box without losing what was recorded. Boxes with the same "Either/or group" name can't both be checked: checking one unchecks the other (Ready for Release and Ready for Housing share "Release or Housing"). Changes take effect when you save.</p>
            <div class="table-wrap"><table class="addon-cols">
              <thead><tr><th style="width:36px;"></th><th>Label</th><th style="width:170px;">Row color</th><th style="width:300px;">Who can check it</th><th style="width:170px;" title="Boxes with the same group name are either/or: checking one unchecks the others">Either/or group</th><th style="width:60px;">Show</th><th style="width:190px;"></th></tr></thead>
              <tbody id="bi-cols-body">
              <?php foreach ($cols as $i => $c) { echo self::column_row($i, $c); } // escaped in column_row ?>
              </tbody>
            </table></div>
            <template id="bi-col-template"><?php echo self::column_row('__I__', array('key' => '', 'label' => '', 'active' => 1, 'color' => '', 'who' => 'all', 'group' => '')); // escaped ?></template>

            <h4>Column widths on the board</h4>
            <p class="muted">Width of each column in pixels. Leave a box empty (or 0) for automatic. Last Name and First Name are never made narrower than the name in them, whatever is set here. If the widths add up to more than the window, the board shrinks the automatic columns first, then scrolls sideways.</p>
            <div class="bi-widths">
              <?php foreach (ccdf_bi_width_columns() as $wk => $wl): $wv = (int) $s['widths'][$wk]; ?>
                <label class="bi-width"><span><?php echo esc_html($wl); ?></span>
                  <span class="bi-width-in"><input type="number" name="width[<?php echo esc_attr($wk); ?>]" min="0" max="400" step="1" value="<?php echo $wv > 0 ? (int) $wv : ''; ?>" placeholder="Auto" aria-label="<?php echo esc_attr($wl . ' width in pixels'); ?>"> px</span>
                </label>
              <?php endforeach; ?>
            </div>
            <style>.ccdf .bi-widths{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:8px 16px;margin:6px 0 18px}.ccdf .bi-width{display:flex;align-items:center;justify-content:space-between;gap:8px;font-weight:600}.ccdf .bi-width-in{display:inline-flex;align-items:center;gap:4px;font-weight:400}.ccdf .bi-width input{width:82px}</style>

            <h4>Row colors and time alerts</h4>
            <p class="muted">Order of priority: overdue (red), warning (yellow), checked boxes that color the row (the right-most one wins, e.g. Ready for Housing or Ready for Release), Sex - Other or Transgender (purple), juvenile. Time in System is measured from when the person was added.</p>
            <div class="grid-2">
              <div class="form-group bi-colors">
                <span class="field-label">Colors</span>
                <label class="check"><input type="color" name="trans_color" value="<?php echo esc_attr($al['trans_color']); ?>"> Sex - Other or Transgender (T)</label>
                <label class="check"><input type="color" name="warn_color" value="<?php echo esc_attr($al['warn_color']); ?>"> Warning (yellow)</label>
                <label class="check"><input type="color" name="over_color" value="<?php echo esc_attr($al['over_color']); ?>"> Overdue (red)</label>
              </div>
              <div class="form-group">
                <span class="field-label">Adults</span>
                Yellow from <?php echo $hrs('adult_warn', $al['adult_warn']); ?> hours, red at <?php echo $hrs('adult_over', $al['adult_over']); ?> hours or more
              </div>
              <div class="form-group">
                <span class="field-label">Juveniles</span>
                Yellow from <?php echo $hrs('juv_warn', $al['juv_warn']); ?> hours, red at <?php echo $hrs('juv_over', $al['juv_over']); ?> hours or more
              </div>
            </div>
            <?php
            $w    = $s['watch'];
            $doc  = ccdf_bi_watch_doc();
            $pdfs = get_posts(array('post_type' => 'attachment', 'post_mime_type' => 'application/pdf', 'post_status' => 'inherit', 'numberposts' => 100, 'orderby' => 'date', 'order' => 'DESC'));
            ?>
            <h4>Booking watch log alert</h4>
            <p class="muted">When someone has been in booking this long, every open intake board shows a pop-up (with a sound) saying a booking watch log needs to be started. It repeats until an officer clicks "Watch log started", which is written to the Booking shift log. The form below can be printed or downloaded from the pop-up and from the board's toolbar.</p>
            <div class="grid-2">
              <div class="form-group">
                <label class="check"><input type="checkbox" name="watch_enabled" value="1"<?php checked((int) $w['enabled'], 1); ?>> Show the watch log alert</label>
                <label class="check"><input type="checkbox" name="watch_sound" value="1"<?php checked((int) $w['sound'], 1); ?>> Play a sound with the alert</label>
                <div style="margin-top:8px;">Alert at <?php echo $hrs('watch_hours', $w['hours']); ?> hours or more in booking (adults and juveniles)</div>
                <div style="margin-top:8px;">Remind again every <input type="number" name="watch_repeat" min="1" max="60" step="1" value="<?php echo esc_attr((int) $w['repeat']); ?>" class="bi-hours"> minutes until marked started</div>
                <span class="field-label" style="margin-top:16px;">Security check reminders (once the watch log is started)</span>
                <label class="check"><input type="checkbox" name="check_enabled" value="1"<?php checked((int) $w['check_enabled'], 1); ?>> Remind officers to check each person on watch</label>
                <div style="margin-top:8px;">At a random time between <input type="number" name="check_min" min="1" max="60" step="0.5" value="<?php echo esc_attr($w['check_min']); ?>" class="bi-hours"> and <input type="number" name="check_max" min="1" max="60" step="0.5" value="<?php echo esc_attr($w['check_max']); ?>" class="bi-hours"> minutes after the last check</div>
                <label for="bi_check_text" style="margin-top:8px;display:block;">Reminder text</label>
                <input type="text" name="check_text" id="bi_check_text" maxlength="300" value="<?php echo esc_attr($w['check_text']); ?>" style="width:100%;">
                <label class="check" style="margin-top:8px;"><input type="checkbox" name="check_log" value="1"<?php checked((int) $w['check_log'], 1); ?>> Also write each completed check to the Booking shift log (about 4 entries an hour per person)</label>
              </div>
              <div class="form-group">
                <span class="field-label">Booking Watch Log form</span>
                <label class="check"><input type="radio" name="watch_doc_source" value="builtin"<?php checked($w['doc_source'], 'builtin'); ?>> The Booking Watch Log included with the plugin (<a href="<?php echo esc_url(CCDF_BI_URL . 'assets/booking-watch-log.pdf'); ?>" target="_blank" rel="noopener">view</a>)</label>
                <label class="check"><input type="radio" name="watch_doc_source" value="none"<?php checked($w['doc_source'], 'none'); ?>> None</label>
                <label class="check"><input type="radio" name="watch_doc_source" value="media"<?php checked($w['doc_source'], 'media'); ?>> A PDF stored on this site</label>
                <div style="margin:4px 0 8px 26px;">
                  <select name="watch_doc_id" aria-label="PDF in the Media Library" style="margin-bottom:6px;">
                    <option value="0">— Choose a PDF already uploaded —</option>
                    <?php foreach ($pdfs as $pdf): ?><option value="<?php echo (int) $pdf->ID; ?>"<?php selected((int) $w['doc_id'], (int) $pdf->ID); ?>><?php echo esc_html(get_the_title($pdf) . ' (' . basename((string) get_attached_file($pdf->ID)) . ')'); ?></option><?php endforeach; ?>
                  </select>
                  <label for="bi_watch_file" class="muted" style="display:block;">or upload a new PDF (replaces the choice above when you save):</label>
                  <input type="file" name="watch_doc_file" id="bi_watch_file" accept="application/pdf,.pdf">
                </div>
                <label class="check"><input type="radio" name="watch_doc_source" value="url"<?php checked($w['doc_source'], 'url'); ?>> A link to another location</label>
                <div style="margin:4px 0 0 26px;"><input type="text" inputmode="url" name="watch_doc_url" value="<?php echo esc_attr($w['doc_url']); ?>" placeholder="https://… (shared drive, SharePoint, another site)" style="width:100%;"></div>
                <?php if ($doc): ?><small class="muted">Current form: <a href="<?php echo esc_url($doc['url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($doc['name']); ?></a></small><?php endif; ?>
                <small class="muted" style="display:block;margin-top:4px;">A fillable PDF stored on this site is filled in for each person when printed: fields named Inmate Name, Inmate Number, Assigned Cell, Start Date and End Date get the person's details. Other PDFs and links print blank.</small>
              </div>
            </div>
            <button type="submit">💾 Save Booking Intake settings</button>
          </form>
        </div>
        <?php
    }
}
