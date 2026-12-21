<?php
/**
 * CCDF RHU Roster module.
 *   [ccdf_rhu_roster]                 the roster page (login required, never cached, full window)
 *   ccdf_app_quick_buttons            one "RHU ROSTER" button on the Shift Log Entry screen (RHU post only)
 *   GET  ccdf/v1/rhu-roster           roster (facility logbook users)
 *   POST ccdf/v1/rhu-roster/update    change a record   (supervisors) -> RHU ROSTER UPDATE log entry
 *   POST ccdf/v1/rhu-roster/release   release an inmate (supervisors) -> RHU RELEASE log entry
 *   Admin Panel > RHU Roster          settings: roster page, signatures (WordPress Administrators)
 */
if (!defined('ABSPATH')) {
    exit;
}

class CCDF_RR_Plugin
{
    const NS = 'ccdf/v1';

    public static function init()
    {
        add_shortcode('ccdf_rhu_roster', array(__CLASS__, 'shortcode'));
        add_filter('ccdf_page_shortcodes', function ($tags) {
            $tags[] = 'ccdf_rhu_roster';
            return $tags;
        });
        add_filter('ccdf_standalone_styles', function ($h) {
            $h[] = 'ccdf-rhu-roster';
            return $h;
        });
        add_filter('ccdf_standalone_scripts', function ($h) {
            $h[] = 'ccdf-rhu-roster';
            $h[] = 'ccdf-rhu-roster-button';
            $h[] = 'ccdf-rr-admin';             // Admin Panel > RHU Roster (cell list) on the front-end panel page
            return $h;
        });
        add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('ccdf_app_quick_buttons', array(__CLASS__, 'entry_button'));
        add_action('ccdf_app_enqueue', array(__CLASS__, 'enqueue_button'));
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('admin_menu', array(__CLASS__, 'menu'), 20);
        add_filter('ccdf_admin_sections', array(__CLASS__, 'admin_section'));
        add_filter('ccdf_rhu_cell_taken', array(__CLASS__, 'cell_taken'), 10, 3);
    }

    /** Who holds $cell on the roster ("NAME (Booking # X)"), or '' if it is free or held by $booking itself. */
    public static function cell_taken($who, $cell, $booking)
    {
        $o = ccdf_rr_occupied(ccdf_rr_key($booking));
        $k = strtolower(trim((string) $cell));
        return isset($o[$k]) ? $o[$k]['name'] . ' (Booking # ' . $o[$k]['booking'] . ')' : $who;
    }

    public static function register_assets()
    {
        wp_register_style('ccdf-rhu-roster', CCDF_RR_URL . 'assets/roster.css', array('ccdf'), CCDF_RR_VERSION);
        wp_register_script('ccdf-rhu-roster', CCDF_RR_URL . 'assets/roster.js', array(), CCDF_RR_VERSION, true);
        wp_register_script('ccdf-rhu-roster-button', CCDF_RR_URL . 'assets/entry-button.js', array('ccdf-app'), CCDF_RR_VERSION, true);
    }

    // ------------------------------------------------------------------ Shift Log Entry: the one button
    public static function entry_button()
    {
        $url = ccdf_rr_page_url();
        if ($url === '') {
            return;   // no roster page yet: nothing to link to
        }
        echo '<a id="btn-rhu-roster" href="' . esc_url($url) . '" data-posts="' . esc_attr(wp_json_encode(ccdf_rr_access_posts())) . '" class="quick-btn colored hidden" style="' . esc_attr(ccdf_qa_style('#334155')) . '" title="Open the RHU Roster">🔒 RHU ROSTER</a>';
    }

    public static function enqueue_button()
    {
        if (!wp_script_is('ccdf-rhu-roster-button', 'registered')) {
            self::register_assets();
        }
        if (ccdf_rr_page_url() !== '') {
            wp_enqueue_script('ccdf-rhu-roster-button');
        }
    }

    // ------------------------------------------------------------------ [ccdf_rhu_roster]
    public static function shortcode($atts = array())
    {
        if (!is_user_logged_in()) {
            return self::notice(__('Please log in to view the RHU Roster.', 'ccdf-rhu-roster'), true);
        }
        $c0 = CCDF_Auth::ctx();
        if ($c0['status'] === 'ok' && empty($c0['is_external']) && !ccdf_rr_on_access_post()) {
            $cur = ccdf_active_post();
            return self::notice(sprintf(
                /* translators: 1: allowed posts, 2: the user's post */
                __('The RHU Roster is only available to officers working: %1$s. %2$s Choose one of those posts on the Shift Log setup screen, then open the RHU Roster again.', 'ccdf-rhu-roster'),
                implode(', ', ccdf_rr_access_posts()) ?: __('(no posts selected)', 'ccdf-rhu-roster'),
                $cur !== '' ? sprintf(__('Your active post is %s.', 'ccdf-rhu-roster'), $cur) : __('You have not chosen a post on the Shift Log yet.', 'ccdf-rhu-roster')
            ), false, true);
        }
        if (!ccdf_rr_can_view()) {
            return self::notice(CCDF_Auth::ctx()['status'] === 'ok'
                ? __('Your account can only view the Facility Overview.', 'ccdf-rhu-roster')
                : CCDF_Auth::message(CCDF_Auth::ctx()));
        }
        $pid = get_the_ID();
        if ($pid && (int) get_option('ccdf_rr_page_id', 0) !== (int) $pid && get_post_status($pid) === 'publish') {
            update_option('ccdf_rr_page_id', (int) $pid);   // remember where the roster lives (for the entry button)
        }
        if (!wp_style_is('ccdf-rhu-roster', 'registered')) {
            self::register_assets();
        }
        $theme = CCDF_Frontend::enqueue_base();
        wp_enqueue_style('ccdf-rhu-roster');
        wp_enqueue_script('ccdf-rhu-roster');
        $c     = CCDF_Auth::ctx();
        $is_sv = ccdf_rr_is_rhu_supervisor();
        wp_add_inline_script('ccdf-rhu-roster', 'window.CCDF_RR = ' . wp_json_encode(array(
            'restUrl'    => esc_url_raw(rest_url(self::NS . '/')),
            'nonce'      => wp_create_nonce('wp_rest'),
            'ajaxUrl'    => esc_url_raw(admin_url('admin-ajax.php')),
            'loginUrl'   => esc_url_raw(wp_login_url(get_permalink() ?: home_url())),
            'canEdit'    => $is_sv,
            'userName'   => ccdf_formal_name($c['wp_user'], $c['display_name']),
            'reasons'    => ccdf_rhu_reasons(),
            'facility'   => (string) CCDF_Settings::opt('facility_name'),
        )) . ';', 'before');

        ob_start();
        include CCDF_RR_DIR . 'templates/roster.php';
        return CCDF_Frontend::slot(ccdf_compact_html(ob_get_clean()));
    }

    private static function notice($message, $login = false, $back = false)
    {
        $theme = CCDF_Frontend::enqueue_base();
        $html  = '<div class="ccdf" data-theme="' . esc_attr($theme) . '"><div class="container"><div class="card"><h3>RHU Roster</h3><p>' . esc_html($message) . '</p>';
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
        register_rest_route(self::NS, '/rhu-roster', array(
            'methods' => 'GET', 'callback' => array(__CLASS__, 'rest_list'), 'permission_callback' => array(__CLASS__, 'perm_view'),
        ));
        register_rest_route(self::NS, '/rhu-cells', array(
            'methods' => 'GET', 'callback' => array(__CLASS__, 'rest_cells'), 'permission_callback' => array('CCDF_REST', 'perm_officer'),
        ));
        register_rest_route(self::NS, '/rhu-roster/update', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'rest_update'), 'permission_callback' => array(__CLASS__, 'perm_edit'),
        ));
        register_rest_route(self::NS, '/rhu-roster/release', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'rest_release'), 'permission_callback' => array(__CLASS__, 'perm_edit'),
        ));
    }

    public static function perm_view()
    {
        if (!is_user_logged_in()) {
            return new WP_Error('ccdf_session', __('Session expired. Please log in again.', 'ccdf-rhu-roster'), array('status' => 401));
        }
        if (!ccdf_rr_on_access_post()) {
            return new WP_Error('ccdf_forbidden', __('The RHU Roster is only available on these posts: ', 'ccdf-rhu-roster') . implode(', ', ccdf_rr_access_posts()) . '.', array('status' => 403));
        }
        return ccdf_rr_can_view() ? true : new WP_Error('ccdf_forbidden', __('You do not have access to the RHU Roster.', 'ccdf-rhu-roster'), array('status' => 403));
    }

    public static function perm_edit()
    {
        $v = self::perm_view();
        if ($v !== true) {
            return $v;
        }
        if (!ccdf_rr_is_rhu_supervisor()) {
            ccdf_audit('rhu_roster_denied', 'rhu_roster', null, array('uri' => substr((string) ($_SERVER['REQUEST_URI'] ?? ''), 0, 200)));
            return new WP_Error('ccdf_forbidden', __('Only a supervisor can change the RHU Roster.', 'ccdf-rhu-roster'), array('status' => 403));
        }
        return true;
    }

    private static function out($data, $status = 200)
    {
        $r = new WP_REST_Response($data, $status);
        $r->header('Cache-Control', 'no-store');
        return $r;
    }

    private static function fail($msg, $status = 422)
    {
        return self::out(array('success' => false, 'error' => $msg), $status);
    }

    /** Cells held on the roster (RHU ENTRY form: those cells are left out of the Cell # dropdown). */
    public static function rest_cells()
    {
        $held = array_map(function ($o) { return $o['cell']; }, array_values(ccdf_rr_occupied()));
        return self::out(array('success' => true, 'occupied' => $held));
    }

    public static function rest_list()
    {
        return self::out(array('success' => true, 'today' => wp_date('Y-m-d'), 'now' => wp_date('Hi'), 'canEdit' => ccdf_rr_is_rhu_supervisor(), 'roster' => ccdf_rr_roster(), 'cells' => array_map(function ($c) { return array('name' => $c['name'], 'color' => $c['color'], 'temp' => $c['temp']); }, ccdf_rhu_cells())));
    }

    /** One-line text field from the request (newlines/tabs collapsed), or null if too long. */
    private static function field($in, $k, $max)
    {
        $v = isset($in[$k]) && is_string($in[$k]) ? $in[$k] : '';
        $v = trim(preg_replace('/[\r\n\t]+/', ' ', wp_check_invalid_utf8($v)));
        return mb_strlen($v) > $max ? null : $v;
    }

    /** Record (by key) checked against the revision the supervisor was looking at. */
    private static function locate($in)
    {
        $key = ccdf_rr_key(isset($in['key']) && is_string($in['key']) ? $in['key'] : '');
        $rec = $key !== '' ? ccdf_rr_find($key) : null;
        if (!$rec) {
            return new WP_Error('gone', __('That inmate is no longer on the RHU roster (released, or the placement was voided). Refresh the roster.', 'ccdf-rhu-roster'));
        }
        if (isset($in['rev']) && (int) $in['rev'] !== (int) $rec['rev']) {
            return new WP_Error('stale', __('This record was changed by someone else while you were editing. Refresh the roster and try again.', 'ccdf-rhu-roster'));
        }
        return $rec;
    }

    public static function rest_update(WP_REST_Request $req)
    {
        $in  = (array) $req->get_json_params();
        $rec = self::locate($in);
        if (is_wp_error($rec)) {
            return self::fail($rec->get_error_message(), 409);
        }
        $limits = array('name' => 100, 'cell' => 50, 'reason' => 300, 'needs' => 300, 'other' => 100, 'why' => 300, 'booking' => 50);
        $v = array();
        foreach ($limits as $k => $max) {
            $v[$k] = self::field($in, $k, $max);
            if ($v[$k] === null) {
                return self::fail(sprintf('A field is too long (%d characters maximum).', $max));
            }
        }
        // Moving into or back from a Temporary location (e.g. a shower) needs no typed reason.
        $cell_moved = strcasecmp($v['cell'], trim((string) $rec['cell'])) !== 0;
        if ($v['why'] === '' && $cell_moved && (ccdf_rhu_cell_is_temp($v['cell']) || ccdf_rhu_cell_is_temp($rec['cell']))) {
            $v['why'] = ccdf_rhu_cell_is_temp($v['cell']) ? 'Temporary Assignment' : 'Returned from Temporary Assignment';
        }
        foreach (array('name' => 'Inmate Name', 'cell' => 'Cell #', 'needs' => 'Special Medical or Psychiatric Needs (enter None or N/A)', 'why' => 'Reason for Change') as $k => $label) {
            if ($v[$k] === '') {
                return self::fail("Enter the {$label}.");
            }
        }
        if (ccdf_rhu_cells() && strcasecmp($v['cell'], trim((string) $rec['cell'])) !== 0) {
            $cell = ccdf_rhu_cell_match($v['cell']);
            if ($cell === '') {
                return self::fail('Choose the Cell # from the list (the list may have changed: refresh the page).');
            }
            $v['cell'] = $cell;
        } elseif (strcasecmp($v['cell'], trim((string) $rec['cell'])) === 0) {
            $v['cell'] = $rec['cell'];   // unchanged (an older cell name no longer in the list is kept)
        }
        // One inmate per cell: another inmate's cell (or Home Cell) cannot be given out.
        $home = (string) $rec['home'];
        if ($cell_moved) {
            $held = ccdf_rr_occupied($rec['key']);
            if (isset($held[strtolower($v['cell'])])) {
                $o = $held[strtolower($v['cell'])];
                return self::fail(sprintf('%s is already assigned to %s (Booking # %s). Choose another cell.', $v['cell'], $o['name'], $o['booking']));
            }
            if (ccdf_rhu_cell_is_temp($v['cell'])) {
                // Into a Temporary location: the cell they came from is kept for them as the Home Cell.
                $home = ccdf_rhu_cell_is_temp($rec['cell']) ? $home : (string) $rec['cell'];
            } else {
                $home = '';   // into a regular cell: no Home Cell is held any more
            }
        }
        // Reason for Change: one from the Admin Panel list, or "Other - <text>"; the automatic
        // Temporary Assignment reasons only when the inmate moves into or back from a Temporary location.
        $auto      = ccdf_rr_auto_reasons();
        $temp_move = $cell_moved && (ccdf_rhu_cell_is_temp($v['cell']) || ccdf_rhu_cell_is_temp($rec['cell']));
        $why_ok    = '';
        if ($temp_move && in_array($v['why'], $auto, true)) {
            $why_ok = $v['why'];
        } elseif (preg_match('/^Other\s*-\s*(.*)$/is', $v['why'], $m)) {
            if (mb_strlen(trim($m[1])) < 3) {
                return self::fail('Describe the "Other" Reason for Change.');
            }
            $why_ok = 'Other - ' . trim($m[1]);
        } else {
            foreach (ccdf_rr_change_reasons() as $r) {
                if (strcasecmp($r['name'], $v['why']) === 0) {
                    $why_ok = $r['name'];
                }
            }
        }
        if ($why_ok === '') {
            return self::fail('Choose a Reason for Change from the list (the list may have changed: refresh the page).');
        }
        $v['why'] = $why_ok;
        // Placement type: checked codes (PH, PC, AC, DC, Other - description).
        $picked = isset($in['types']) && is_array($in['types']) ? $in['types'] : array();
        $types  = array();
        foreach (ccdf_rhu_reasons() as $code) {
            if (in_array($code, $picked, true)) {
                $types[] = $code === 'Other' ? 'Other - ' . $v['other'] : $code;
            }
        }
        if (!$types) {
            return self::fail('Check at least one Admission Type (Status).');
        }
        if (in_array('Other', $picked, true) && $v['other'] === '') {
            return self::fail('Describe the "Other" admission type.');
        }
        $recommend = $rec['recommend'];   // reviews are circled by hand on the printed roster
        $rel_raw   = isset($in['release']) && is_string($in['release']) ? trim($in['release']) : 'TBD';
        if (strtoupper($rel_raw) === 'TBD' || $rel_raw === '') {
            $release = 'TBD';
        } else {
            $rd = ccdf_mdy_to_db($rel_raw);
            if (!$rd || !ccdf_valid_date($rd)) {
                return self::fail('EOS Date must be TBD or a valid date.');
            }
            if ($rd < $rec['placed_date']) {
                return self::fail('The EOS Date cannot be before the Date of Placement (' . ccdf_fmt_date($rec['placed_date']) . ').');
            }
            $release = ccdf_fmt_date($rd);
        }
        $new = array(
            'name'      => $v['name'],
            'cell'      => $v['cell'],
            'type'      => implode(', ', $types),
            'reason'    => $v['reason'],
            'recommend' => $recommend,
            'release'   => $release,
            'needs'     => $v['needs'],
            'home'      => $home,
        );
        $old     = self::old_values($rec);
        $changed = array();
        foreach ($new as $k => $val) {
            if ((string) $val !== (string) $old[$k]) {
                $changed[$k] = $val;
            }
        }
        $booking_fix = '';   // the booking # is not edited on the roster (older corrections still apply)
        if (!$changed && $booking_fix === '') {
            return self::fail('Nothing was changed.');
        }

        $id = self::write_update($rec, $new, $old, $changed, $v['why'], $booking_fix);
        if (is_wp_error($id)) {
            return self::fail($id->get_error_message(), 500);
        }
        return self::out(array('success' => true, 'id' => $id));
    }

    /** Current values of the editable fields, as written in the log. */
    private static function old_values($rec)
    {
        return array(
            'name' => $rec['name'], 'cell' => $rec['cell'], 'type' => $rec['type'], 'reason' => $rec['reason'],
            'recommend' => $rec['recommend'],
            'release' => $rec['release'], 'needs' => $rec['needs'], 'home' => (string) $rec['home'],
        );
    }

    /**
     * Writes an RHU ROSTER UPDATE entry. Inmate name, booking #, admission type and reason for
     * admission are always written so the log entry stands on its own; other fields only when changed.
     */
    private static function write_update($rec, $new, $old, $changed, $why, $booking_fix = '')
    {
        $labels = ccdf_rr_update_labels();
        $block  = "RHU ROSTER UPDATE\nInmate Name: " . $new['name'] . "\nBooking #: " . $rec['booking'];
        if ($booking_fix !== '') {
            $block .= "\nCorrected Booking #: " . $booking_fix;
        }
        $block .= "\n" . $labels['type'] . ': ' . ($new['type'] !== '' ? $new['type'] : 'Not recorded')
            . "\n" . $labels['reason'] . ': ' . ($new['reason'] !== '' ? $new['reason'] : 'Not recorded');
        $prev = array();
        foreach ($changed as $k => $val) {
            if (!in_array($k, array('name', 'type', 'reason'), true)) {
                $block .= "\n" . $labels[$k] . ': ' . ($val === '' ? 'N/A' : $val);
            }
            $prev[] = $labels[$k] . ': ' . ($old[$k] === '' ? '(blank)' : $old[$k]);
        }
        if ($booking_fix !== '') {
            $prev[] = 'Booking #: ' . $rec['booking'];
        }
        if ($why !== '') {
            $block .= "\nReason for Change: " . $why;
        }
        $block .= "\nPrevious: " . implode('; ', $prev);
        $id = ccdf_rr_write_log($rec['unit'], $block);
        if (!is_wp_error($id)) {
            ccdf_audit('rhu_roster_update', 'log_entry', $id, array('booking' => $rec['booking'], 'changed' => array_keys($changed), 'booking_fix' => $booking_fix));
        }
        return $id;
    }

    public static function rest_release(WP_REST_Request $req)
    {
        $in  = (array) $req->get_json_params();
        $rec = self::locate($in);
        if (is_wp_error($rec)) {
            return self::fail($rec->get_error_message(), 409);
        }
        $rd = ccdf_mdy_to_db(isset($in['date']) && is_string($in['date']) ? $in['date'] : '');
        if (!$rd || !ccdf_valid_date($rd)) {
            return self::fail('Date of Release must be a valid date.');
        }
        if ($rd < $rec['placed_date']) {
            return self::fail('The Date of Release cannot be before the Date of Placement (' . ccdf_fmt_date($rec['placed_date']) . ').');
        }
        if ($rd > wp_date('Y-m-d')) {
            return self::fail('The Date of Release cannot be in the future.');
        }
        $rt = isset($in['time']) && is_string($in['time']) ? trim($in['time']) : '';
        if (!preg_match(CCDF_TIME_REGEX, $rt)) {
            return self::fail('Time of Release must be HHMM (0000-2359).');
        }
        $to = self::field($in, 'to', 100);
        $by = self::field($in, 'authorized', 100);
        $re = self::field($in, 'remarks', 1000);
        $why = self::field($in, 'reason', 300);
        if ($to === null || $by === null || $re === null || $why === null) {
            return self::fail('A field is too long.');
        }
        if (mb_strlen($why) < 3) {
            return self::fail('Enter the Reason for Release.');
        }
        if ($to === '' || $by === '') {
            return self::fail($to === '' ? 'Enter where the inmate was Released To.' : 'Enter who Authorized the release.');
        }
        // Same labels as ccdf_rhu_release_labels() in the core plugin (shown as a table in the log).
        $type   = $rec['type'] !== '' ? $rec['type'] : 'Not recorded';
        $reason = $rec['reason'] !== '' ? $rec['reason'] : 'Not recorded';
        $block = "RHU RELEASE\nInmate Name: {$rec['name']}\nBooking #: {$rec['booking']}\nCell #: {$rec['cell']}\nAdmission Type: {$type}\nReason for Admission: {$reason}\nDate of Placement: "
            . ccdf_fmt_date($rec['placed_date']) . "\nDate of Release: " . ccdf_fmt_date($rd) . "\nTime of Release: {$rt}\nReleased To: {$to}\nAuthorized By: {$by}\nReason for Release: {$why}";
        if ($re !== '') {
            $block .= "\n" . $re;
        }
        $id = ccdf_rr_write_log($rec['unit'], $block);
        if (is_wp_error($id)) {
            return self::fail($id->get_error_message(), 500);
        }
        ccdf_audit('rhu_roster_release', 'log_entry', $id, array('booking' => $rec['booking']));
        return self::out(array('success' => true, 'id' => $id));
    }

    // ------------------------------------------------------------------ settings (wp-admin)
    public static function menu()
    {
        // Shortcut in the WordPress menu; the settings live in the logbook's Admin Panel.
        add_submenu_page('ccdf-logbook', 'RHU Roster', 'RHU Roster', 'manage_options', 'admin.php?page=ccdf-logbook&ccdf_s=rhu');
    }

    /** Admin Panel section "RHU Roster" (WordPress Administrators only). */
    public static function admin_section($sections)
    {
        $sections['rhu'] = array(
            'label'    => '🔒 RHU Roster',
            'render'   => array(__CLASS__, 'render_settings'),
            'save'     => array(__CLASS__, 'save_settings'),
            'lb_admin' => false,
        );
        return $sections;
    }

    /** Saves the RHU Roster settings. Returns true or an error message. */
    public static function save_settings()
    {
        if (!ccdf_can_settings()) {
            return 'Only a site administrator or logbook Admin can change the RHU Roster settings.';
        }
        global $wpdb;
        $before = array('page_id' => (int) get_option('ccdf_rr_page_id', 0), 'signatures' => ccdf_rr_signature_labels(), 'access_posts' => ccdf_rr_access_posts());
        $valid  = (array) $wpdb->get_col('SELECT unit_name FROM `' . CCDF_DB::t('post') . '` WHERE is_active = 1');
        $access = array_values(array_intersect(array_unique(array_map(function ($p) {
            return sanitize_text_field(wp_unslash((string) $p));
        }, (array) ($_POST['ccdf_rr_access_posts'] ?? array()))), $valid));
        $page   = max(0, (int) ($_POST['ccdf_rr_page_id'] ?? 0));
        $sigs   = array();
        for ($i = 0; $i < 4; $i++) {
            $sigs[] = mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['ccdf_rr_sig'][$i] ?? ''))), 0, 60);
        }
        $cells = self::parse_cells();
        if (is_string($cells)) {
            return $cells;
        }
        $reasons = self::parse_reasons();
        if (is_string($reasons)) {
            return $reasons;
        }
        $before['cells']   = array_column(ccdf_rhu_cells(), 'name');
        $before['reasons'] = array_column(ccdf_rr_change_reasons(), 'name');
        update_option('ccdf_rr_change_reasons', $reasons, false);
        update_option('ccdf_rhu_cells', $cells, false);
        update_option('ccdf_rr_page_id', $page);
        update_option('ccdf_rr_signatures', $sigs, false);
        update_option('ccdf_rr_access_posts', $access, false);
        ccdf_audit('rhu_roster_settings', 'settings', null, array('before' => $before, 'after' => array('page_id' => $page, 'signatures' => $sigs, 'access_posts' => $access, 'cells' => array_column($cells, 'name'), 'reasons' => array_column($reasons, 'name'))));
        return true;
    }

    /** Reads the Cells editor rows from the form, in screen order. Returns the list or an error message. */
    private static function parse_cells()
    {
        $rows = array();
        $seen = array();
        $def  = (string) ($_POST['rr_cell_default'] ?? '');
        foreach ((array) ($_POST['rr_cell'] ?? array()) as $i => $c) {
            $c = (array) $c;
            if (!empty($c['deleted'])) {
                continue;
            }
            $name = mb_substr(sanitize_text_field(wp_unslash((string) ($c['label'] ?? ''))), 0, 50);
            if ($name === '') {
                continue;   // an empty row
            }
            $k = strtolower($name);
            if (isset($seen[$k])) {
                return 'The cell "' . $name . '" is in the RHU cell list twice.';
            }
            $seen[$k] = true;
            $rows[] = array(
                'name'    => $name,
                'color'   => !empty($c['use_color']) ? strtolower((string) sanitize_hex_color(wp_unslash((string) ($c['color'] ?? '')))) : '',
                'active'  => !empty($c['active']) ? 1 : 0,
                'default' => (string) $i === $def ? 1 : 0,
                'temp'    => !empty($c['temp']) ? 1 : 0,
                'order'   => (int) ($c['order'] ?? 0),
            );
        }
        if (count(array_filter(array_column($rows, 'temp'))) > CCDF_RHU_MAX_TEMP) {
            return 'Up to ' . CCDF_RHU_MAX_TEMP . ' RHU cells can be marked Temporary.';
        }
        usort($rows, function ($a, $b) {
            return $a['order'] <=> $b['order'];
        });
        return array_map(function ($r) {
            unset($r['order']);
            return $r;
        }, $rows);
    }

    /** Reads the Reasons for Change rows from the form, in screen order. Returns the list or an error message. */
    private static function parse_reasons()
    {
        $rows     = array();
        $seen     = array();
        $reserved = array_map('strtolower', array_merge(array('Other'), array_values(ccdf_rr_auto_reasons())));
        foreach ((array) ($_POST['rr_reason'] ?? array()) as $c) {
            $c = (array) $c;
            if (!empty($c['deleted'])) {
                continue;
            }
            $name = mb_substr(sanitize_text_field(wp_unslash((string) ($c['label'] ?? ''))), 0, 100);
            if ($name === '') {
                continue;
            }
            $k = strtolower($name);
            if (in_array($k, $reserved, true) || strpos($k, 'other -') === 0) {
                return '"' . $name . '" is built in (Other and the Temporary Assignment reasons are added by the roster itself). Use another name.';
            }
            if (isset($seen[$k])) {
                return 'The reason "' . $name . '" is in the Reasons for Change list twice.';
            }
            $seen[$k] = true;
            $rows[]   = array('name' => $name, 'active' => !empty($c['active']) ? 1 : 0, 'order' => (int) ($c['order'] ?? 0));
        }
        usort($rows, function ($a, $b) {
            return $a['order'] <=> $b['order'];
        });
        return array_map(function ($r) {
            unset($r['order']);
            return $r;
        }, $rows);
    }

    /** One row of the Reasons for Change list (also the template for "Add Reason"). */
    private static function reason_row($i, $r)
    {
        $n = 'rr_reason[' . $i . ']';
        ob_start();
        ?>
        <tr class="bi-col-row<?php echo empty($r['active']) ? ' inactive' : ''; ?>">
          <td class="bi-col-drag" title="Drag to change the order">&#x283F;<input type="hidden" name="<?php echo esc_attr($n); ?>[order]" value="<?php echo esc_attr($i); ?>" class="bi-col-order"><input type="hidden" name="<?php echo esc_attr($n); ?>[deleted]" value="" class="bi-col-deleted"></td>
          <td><input type="text" name="<?php echo esc_attr($n); ?>[label]" maxlength="100" value="<?php echo esc_attr((string) ($r['name'] ?? '')); ?>" placeholder="Reason for change" aria-label="Reason for change" class="bi-col-label"></td>
          <td style="text-align:center;"><label class="check" style="justify-content:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[active]" value="1"<?php checked(!isset($r['active']) || (int) $r['active'] === 1); ?> aria-label="Active"> Active</label></td>
          <td class="bi-col-btns"><button type="button" class="btn-move" data-bi-move="up" title="Move up" aria-label="Move up">&#9650;</button><button type="button" class="btn-move" data-bi-move="down" title="Move down" aria-label="Move down">&#9660;</button><button type="button" class="btn-danger btn-small" data-bi-delete title="Delete">Delete</button></td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** One row of the Cells editor (also the template for "Add cell"). */
    private static function cell_row($i, $c)
    {
        $n     = 'rr_cell[' . $i . ']';
        $color = (string) ($c['color'] ?? '');
        ob_start();
        ?>
        <tr class="bi-col-row">
          <td class="bi-col-drag" title="Drag to change the order">&#x283F;<input type="hidden" name="<?php echo esc_attr($n); ?>[order]" value="<?php echo esc_attr($i); ?>" class="bi-col-order"><input type="hidden" name="<?php echo esc_attr($n); ?>[deleted]" value="" class="bi-col-deleted"></td>
          <td><input type="text" name="<?php echo esc_attr($n); ?>[label]" maxlength="50" value="<?php echo esc_attr((string) ($c['name'] ?? '')); ?>" placeholder="Cell or location" aria-label="Cell name" class="bi-col-label"></td>
          <td class="bi-col-color">
            <label class="check"><input type="checkbox" name="<?php echo esc_attr($n); ?>[use_color]" value="1"<?php checked($color !== ''); ?> class="bi-col-usecolor"> Color</label>
            <input type="color" name="<?php echo esc_attr($n); ?>[color]" value="<?php echo esc_attr($color !== '' ? $color : '#fef08a'); ?>" aria-label="Cell color"<?php echo $color === '' ? ' disabled' : ''; ?>>
          </td>
          <td style="text-align:center;"><input type="radio" name="rr_cell_default" value="<?php echo esc_attr($i); ?>"<?php checked(!empty($c['default'])); ?> aria-label="Default cell"></td>
          <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[temp]" value="1"<?php checked(!empty($c['temp'])); ?> aria-label="Temporary location" class="rr-temp"></td>
          <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[active]" value="1"<?php checked(!isset($c['active']) || (int) $c['active'] === 1); ?> aria-label="Show"></td>
          <td class="bi-col-btns"><button type="button" class="btn-move" data-bi-move="up" title="Move up" aria-label="Move up">&#9650;</button><button type="button" class="btn-move" data-bi-move="down" title="Move down" aria-label="Move down">&#9660;</button><button type="button" class="btn-danger btn-small" data-bi-delete title="Remove">Remove</button></td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /** Admin Panel section markup. */
    public static function render_settings()
    {
        global $wpdb;
        $url = ccdf_rr_page_url();
        wp_enqueue_script('ccdf-rr-admin', CCDF_RR_URL . 'assets/admin-cells.js', array(), CCDF_RR_VERSION, true);
        ?>
        <div class="card">
          <h3>🔒 RHU Roster</h3>
          <p class="muted">The roster is built only from the shift log's RHU entries. Supervisors (logbook Supervisor or Admin role, and site administrators) can change a record or release an inmate on the roster page; each change is saved as a new RHU entry in the log. These settings are for site administrators and logbook Admins.<?php if ($url): ?> <a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">Open the RHU Roster</a><?php endif; ?></p>
          <form method="post" action="<?php echo esc_url(CCDF_Admin::url(array('ccdf_s' => 'rhu'))); ?>" class="addon-settings" id="rr-settings-form">
            <?php CCDF_Admin::hidden('rhu', 'save'); ?>
            <div class="grid-2">
              <div class="form-group">
                <label for="ccdf_rr_page_id">Roster page (holds <code>[ccdf_rhu_roster]</code>)</label>
                <?php wp_dropdown_pages(array('name' => 'ccdf_rr_page_id', 'id' => 'ccdf_rr_page_id', 'selected' => (int) get_option('ccdf_rr_page_id', 0), 'show_option_none' => '— Not set —', 'option_none_value' => '0')); ?>
                <small class="muted">The RHU ROSTER button on the Shift Log Entry screen opens this page.</small>
              </div>
              <div class="form-group">
                <span class="field-label">Signature lines on the printed roster</span>
                <?php foreach (ccdf_rr_signature_labels() as $i => $label): ?>
                  <input type="text" name="ccdf_rr_sig[<?php echo (int) $i; ?>]" maxlength="60" value="<?php echo esc_attr($label); ?>" aria-label="Signature line <?php echo (int) $i + 1; ?>" style="margin-bottom:6px;">
                <?php endforeach; ?>
              </div>
            </div>
            <?php $posts = (array) $wpdb->get_col('SELECT unit_name FROM `' . CCDF_DB::t('post') . '` WHERE is_active = 1 ORDER BY category ASC, sort_order ASC'); $acc = ccdf_rr_access_posts(); ?>
            <div class="form-group" style="margin-top:12px;">
              <span class="field-label">Posts with RHU Roster access</span>
              <style>.ccdf .rr-access-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:2px 12px;max-height:260px;overflow-y:auto;padding:6px 8px;border:1px solid var(--border);border-radius:6px}.ccdf .rr-access-list .check{font-weight:400;margin:2px 0}</style>
              <div class="rr-access-list">
                <?php foreach ($posts as $p): ?>
                  <label class="check"><input type="checkbox" name="ccdf_rr_access_posts[]" value="<?php echo esc_attr($p); ?>"<?php checked(in_array($p, $acc, true)); ?>> <?php echo esc_html($p); ?></label>
                <?php endforeach; ?>
              </div>
              <small class="muted">Officers working a checked post see the 🔒 RHU ROSTER button on their Shift Log Entry screen and can open the roster; anyone working another post is refused. Site administrators and logbook Admins always have access. None checked = the RHU post only.</small>
            </div>

            <?php $cells = ccdf_rhu_cells(); $has_def = (bool) array_filter(array_column($cells, 'default')); ?>
            <div class="bi-cols-head" id="rr-cells-head" style="margin-top:18px;">
              <h4>RHU Cells</h4>
              <button type="button" id="rr-add-cell" class="btn-secondary btn-small">➕ Add cell</button>
            </div>
            <p class="muted">The choices in the Cell # dropdown on the RHU ENTRY form (Shift Log Entry screen) and in the RHU Roster's Edit window, top to bottom; the roster is sorted in this order too. Drag ⠿ (or use ▲ ▼) to change the order. "Color" shades that cell on the roster and in the dropdown. "Default" is already selected when an RHU ENTRY is started. "Show" off hides a cell from the dropdowns without removing it. Only one inmate can hold a cell: a cell assigned to someone on the roster is left out of the dropdowns until that inmate is moved or released. "Temporary" (up to <?php echo (int) CCDF_RHU_MAX_TEMP; ?>, e.g. Shower-Temporary) marks a temporary location: moving an inmate there fills in the Reason for Change as "Temporary Assignment", and their own cell is kept for them (Home Cell) until they go back. Renaming or removing a cell does not change entries already in the log. With no cells listed, Cell # is a free-text box. Changes take effect when you save.</p>
            <div class="table-wrap"><table class="addon-cols">
              <thead><tr><th style="width:36px;"></th><th>Cell / location</th><th style="width:170px;">Color</th><th style="width:80px;">Default</th><th style="width:90px;" title="A temporary location such as a shower (up to <?php echo (int) CCDF_RHU_MAX_TEMP; ?>)">Temporary</th><th style="width:60px;">Show</th><th style="width:190px;"></th></tr></thead>
              <tbody id="rr-cells-body">
              <?php foreach ($cells as $i => $c) { echo self::cell_row($i, $c); } // escaped in cell_row ?>
              </tbody>
            </table></div>
            <p style="margin:6px 0 4px;"><label class="check" style="display:inline-flex;"><input type="radio" name="rr_cell_default" value=""<?php checked(!$has_def); ?>> No default cell (officers choose each time)</label></p>
            <div class="bi-cols-head" id="rr-reasons-head" style="margin-top:18px;">
              <h4>Reasons for Change</h4>
            </div>
            <p class="muted">The choices in the Reason for Change dropdown in the RHU Roster's Edit window, top to bottom. "Other" is always offered last and opens a box for free text. Moves into or back from a Temporary cell fill in "Temporary Assignment" / "Returned from Temporary Assignment" by themselves. Drag ⠿ (or use ▲ ▼) to change the order; uncheck Active to hide a reason without deleting it. Changes take effect when you save.</p>
            <div class="grid-add-1" style="margin-bottom:10px;">
              <div class="form-group" style="margin:0;"><label for="rr-new-reason">Reason name</label><input type="text" id="rr-new-reason" maxlength="100" placeholder="e.g. Rehoused"></div>
              <button type="button" id="rr-add-reason">➕ Add Reason</button>
            </div>
            <div class="table-wrap"><table class="addon-cols">
              <thead><tr><th style="width:36px;"></th><th>Reason for Change</th><th style="width:110px;">Status</th><th style="width:190px;"></th></tr></thead>
              <tbody id="rr-reasons-body">
              <?php foreach (ccdf_rr_change_reasons() as $i => $r) { echo self::reason_row($i, $r); } // escaped in reason_row ?>
              </tbody>
            </table></div>
            <p class="muted" style="margin:6px 0 0;">Always last in the dropdown: <strong>Other</strong> (free text).</p>
            <template id="rr-reason-template"><?php echo self::reason_row('__I__', array('name' => '', 'active' => 1)); // escaped ?></template>

            <template id="rr-cell-template"><?php echo self::cell_row('__I__', array('name' => '', 'color' => '', 'active' => 1, 'default' => 0, 'temp' => 0)); // escaped ?></template>

            <button type="submit" style="margin-top:16px;">💾 Save RHU Roster settings</button>
          </form>
        </div>
        <?php
    }
}
