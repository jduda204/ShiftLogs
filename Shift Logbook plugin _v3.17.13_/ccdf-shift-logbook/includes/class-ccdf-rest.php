<?php
/**
 * REST API (replaces api.php). Namespace: ccdf/v1
 *   GET  /ping              keep-alive, returns a fresh REST nonce
 *   POST /theme             save the user's theme choice
 *   POST /logs              add a log entry
 *   GET  /logs              entries for the active post (today + yesterday on the same card)
 *   GET  /facility-logs     facility overview (supervisors / approved outside accounts)
 *   POST /admin/reorder     drag-and-drop ordering in the Admin Panel
 */

if (!defined('ABSPATH')) {
    exit;
}

class CCDF_REST
{
    const NS = 'ccdf/v1';

    public static function register_routes()
    {
        $any = array(__CLASS__, 'perm_any');
        register_rest_route(self::NS, '/ping', array('methods' => 'GET', 'callback' => array(__CLASS__, 'ping'), 'permission_callback' => $any));
        register_rest_route(self::NS, '/active-post', array('methods' => 'POST', 'callback' => array(__CLASS__, 'set_active_post'), 'permission_callback' => array(__CLASS__, 'perm_officer')));
        register_rest_route(self::NS, '/theme', array('methods' => 'POST', 'callback' => array(__CLASS__, 'set_theme'), 'permission_callback' => $any));
        register_rest_route(self::NS, '/logs', array(
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'insert_log'), 'permission_callback' => array(__CLASS__, 'perm_officer')),
            array('methods' => 'GET', 'callback' => array(__CLASS__, 'get_logs'), 'permission_callback' => array(__CLASS__, 'perm_officer')),
        ));
        register_rest_route(self::NS, '/post-logs', array('methods' => 'GET', 'callback' => array(__CLASS__, 'get_post_logs'), 'permission_callback' => array(__CLASS__, 'perm_officer')));
        register_rest_route(self::NS, '/facility-logs', array('methods' => 'GET', 'callback' => array(__CLASS__, 'get_facility_logs'), 'permission_callback' => array(__CLASS__, 'perm_overview')));
        register_rest_route(self::NS, '/admin/reorder', array('methods' => 'POST', 'callback' => array('CCDF_Admin', 'rest_reorder'), 'permission_callback' => array(__CLASS__, 'perm_panel')));
    }

    /**
     * Security plugins that "restrict the REST API to authenticated users" sometimes refuse a signed-in person
     * (for example a role such as Super User they do not know). For the logbook's own routes only (ccdf/v1),
     * a request that carries a valid sign-in cookie AND a valid REST nonce from the logbook page is the person
     * themselves, so that refusal is lifted. Everything else (other routes, signed-out visitors, a missing or
     * wrong nonce) keeps the other plugin's answer; the logbook's own permission checks still apply.
     */
    public static function allow_own_routes($result)
    {
        if (!is_wp_error($result)) {
            return $result;
        }
        $route = '';
        if (isset($GLOBALS['wp']) && is_object($GLOBALS['wp']) && !empty($GLOBALS['wp']->query_vars['rest_route'])) {
            $route = (string) $GLOBALS['wp']->query_vars['rest_route'];
        } elseif (isset($_GET['rest_route'])) {
            $route = (string) wp_unslash($_GET['rest_route']);
        }
        if (strpos('/' . ltrim($route, '/'), '/' . self::NS . '/') !== 0) {
            return $result;
        }
        $nonce = isset($_SERVER['HTTP_X_WP_NONCE']) ? (string) wp_unslash($_SERVER['HTTP_X_WP_NONCE']) : (isset($_REQUEST['_wpnonce']) ? (string) wp_unslash($_REQUEST['_wpnonce']) : '');
        $uid   = $nonce !== '' ? (int) wp_validate_auth_cookie('', 'logged_in') : 0;
        if ($uid <= 0) {
            return $result;
        }
        $before = get_current_user_id();
        if ($before !== $uid) {
            wp_set_current_user($uid);
        }
        if (!wp_verify_nonce($nonce, 'wp_rest')) {
            if ($before !== $uid) {
                wp_set_current_user($before);
            }
            return $result;
        }
        return true;
    }

    // ------------------------------------------------------------ helpers
    public static function err($message, $status)
    {
        return new WP_REST_Response(array('success' => false, 'error' => $message), $status);
    }

    private static function no_store($data, $status = 200)
    {
        $r = new WP_REST_Response($data, $status);
        $r->header('Cache-Control', 'no-store');
        return $r;
    }

    private static function ctx_error()
    {
        $c = CCDF_Auth::ctx();
        if ($c['status'] === 'guest') {
            return new WP_Error('ccdf_session', __('Session expired. Please log in again.', 'ccdf-logbook'), array('status' => 401));
        }
        if ($c['status'] !== 'ok') {
            return new WP_Error('ccdf_forbidden', CCDF_Auth::message($c), array('status' => 403));
        }
        return null;
    }

    // ------------------------------------------------------------ permissions
    public static function perm_any()
    {
        $e = self::ctx_error();
        return $e ?: true;
    }

    public static function perm_officer()
    {
        $e = self::ctx_error();
        if ($e) {
            return $e;
        }
        if (CCDF_Auth::ctx()['is_external']) {
            return new WP_Error('ccdf_view_only', __('Your account can only view the Facility Overview.', 'ccdf-logbook'), array('status' => 403));
        }
        return true;
    }

    public static function perm_overview()
    {
        $e = self::ctx_error();
        if ($e) {
            return $e;
        }
        $c = CCDF_Auth::ctx();
        if (!$c['is_supervisor'] && !$c['is_external']) {
            return new WP_Error('ccdf_supervisor', __('Supervisor access required.', 'ccdf-logbook'), array('status' => 403));
        }
        return true;
    }

    public static function perm_panel()
    {
        if (!is_user_logged_in()) {
            return new WP_Error('ccdf_session', __('Session expired. Please log in again.', 'ccdf-logbook'), array('status' => 401));
        }
        return CCDF_Auth::ctx()['can_panel'] ? true : new WP_Error('ccdf_forbidden', __('You do not have access to the Administration Panel.', 'ccdf-logbook'), array('status' => 403));
    }

    // ------------------------------------------------------------ endpoints
    public static function ping()
    {
        return self::no_store(array('success' => true, 'nonce' => wp_create_nonce('wp_rest'), 'time' => time(),
            'serverMs' => (int) round(microtime(true) * 1000), 'tzOffsetMin' => (int) round(wp_timezone()->getOffset(new DateTime('now')) / 60)));
    }

    public static function set_theme(WP_REST_Request $req)
    {
        if (!CCDF_Settings::theme_allow_user()) {
            return self::err(__('Theme selection is turned off by an administrator.', 'ccdf-logbook'), 403);
        }
        $t = $req->get_param('theme');
        if (!is_string($t) || !in_array($t, array('light', 'dark', 'auto'), true)) {
            return self::err(__('Invalid theme.', 'ccdf-logbook'), 400);
        }
        update_user_meta(get_current_user_id(), 'ccdf_theme', $t);
        return self::no_store(array('success' => true, 'theme' => $t));
    }

    /** Records the post the officer is working (their Shift Log setup) so add-on pages can be limited to certain posts. */
    public static function set_active_post(WP_REST_Request $req)
    {
        global $wpdb;
        $unit = trim((string) $req->get_param('unit'));
        $ok   = $unit !== '' && $wpdb->get_var($wpdb->prepare('SELECT 1 FROM `' . CCDF_DB::t('post') . '` WHERE is_active = 1 AND unit_name = %s', $unit));
        if (!$ok) {
            return self::err(__('Unknown post.', 'ccdf-logbook'), 400);
        }
        ccdf_set_active_post(get_current_user_id(), $unit, (int) $req->get_param('shift_id'));
        return self::no_store(array('success' => true, 'unit' => $unit));
    }

    public static function insert_log(WP_REST_Request $req)
    {
        global $wpdb;
        $input = $req->get_json_params();
        if (!is_array($input)) {
            return self::err(__('Invalid request.', 'ccdf-logbook'), 400);
        }
        $str = function ($k) use ($input) {
            return isset($input[$k]) && is_string($input[$k]) ? trim($input[$k]) : '';
        };

        // Same entry sent twice (e.g. the connection dropped after the server saved it): return the saved one.
        $client_uuid = isset($input['client_uuid']) && is_string($input['client_uuid']) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $input['client_uuid'])
            ? strtolower($input['client_uuid']) : '';
        if ($client_uuid !== '') {
            $dup = $wpdb->get_row($wpdb->prepare('SELECT id, entry_time FROM `' . CCDF_DB::t('unit_logs') . '` WHERE client_uuid = %s AND user_id = %d', $client_uuid, CCDF_Auth::ctx()['id']));
            if ($dup) {
                return self::no_store(array('success' => true, 'id' => (int) $dup->id, 'entry_time' => $dup->entry_time, 'duplicate' => true));
            }
        }

        // The log date and time are always the facility (WordPress) clock at the moment the entry is
        // saved; the read-only time on the page is only a display and a value sent by the browser is
        // ignored. Exception: an entry that was saved on the device while the connection was down
        // keeps the facility time at which it was saved (within limits) and is marked as sent late.
        $now     = time();
        $ts      = $now;
        $offline = false;
        if (isset($input['queued_ms']) && is_numeric($input['queued_ms'])) {
            $q = (int) floor(((float) $input['queued_ms']) / 1000);
            if ($q > $now + 120) {
                return self::err(__('This entry was saved on the device with a time ahead of the facility clock and cannot be sent. Re-enter it.', 'ccdf-logbook'), 422);
            }
            $max_age = (int) apply_filters('ccdf_offline_max_age', 12 * HOUR_IN_SECONDS);
            if ($now - $q > $max_age) {
                return self::err(sprintf(__('This entry was saved on the device more than %d hours ago and was never sent. Re-enter it as a Late Entry.', 'ccdf-logbook'), (int) round($max_age / HOUR_IN_SECONDS)), 422);
            }
            if ($now - $q > 90) {           // a short delay is just a slow connection: normal entry
                $ts      = $q;
                $offline = true;
            }
        }
        $log_date   = wp_date('Y-m-d', $ts);
        $unit       = $str('unit');
        $entry_time = wp_date('Hi', $ts);
        $category   = $str('category');
        $event_time = $str('event_time');
        $prea_by    = trim(preg_replace('/[\r\n\t*]+/', ' ', wp_check_invalid_utf8($str('prea_by'))));
        $shift_id   = isset($input['shift_id']) ? (int) $input['shift_id'] : 0;

        // Details are stored raw (after UTF-8/newline cleanup) and escaped on output.
        $details = wp_check_invalid_utf8($str('details'));
        $details = trim(str_replace(array("\0", "\r\n", "\r"), array('', "\n", "\n"), $details));

        // START OF SHIFT header: required fields; date is always today (server time).
        if (isset($input['sos']) && is_array($input['sos'])) {
            $clean = function ($k) use ($input) {
                $v = isset($input['sos'][$k]) && is_string($input['sos'][$k]) ? $input['sos'][$k] : '';
                return trim(preg_replace('/[\r\n\t]+/', ' ', wp_check_invalid_utf8($v)));
            };
            $f = array('Card' => $clean('card'), 'Shift Supervisor(s)' => $clean('ss'), 'Asst. Shift Supervisor(s)' => $clean('as'), 'Floor Officer(s)' => $clean('floor'), 'Tower Officer' => $clean('tower'));
            foreach ($f as $label => $val) {
                if ($val === '') {
                    return self::err("Start of shift header: {$label} is required (enter N/A if none).", 422);
                }
                $max = in_array($label, array('Asst. Shift Supervisor(s)', 'Floor Officer(s)'), true) ? 300 : 100;
                if (mb_strlen($val) > $max) {
                    return self::err("Start of shift header: {$label} is too long ({$max} characters maximum).", 422);
                }
            }
            if (strpos($details, "START OF SHIFT HEADER\n") !== 0) {      // normally the page already placed it
                $block = "START OF SHIFT HEADER\nDate: " . wp_date('m/d/Y', $ts);
                foreach ($f as $label => $val) {
                    $block .= "\n{$label}: {$val}";
                }
                $details = $details === '' ? $block : $block . "\n" . $details;
            }
        }

        // COUNT form (Count Complete on housing posts): times + one number per unit.
        if (isset($input['count']) && is_array($input['count'])) {
            $labels = ccdf_count_labels($unit);
            if (!$labels) {
                return self::err(__('This post does not use the count form.', 'ccdf-logbook'), 422);
            }
            $c_start = isset($input['count']['start']) && is_string($input['count']['start']) ? trim($input['count']['start']) : '';
            $c_end   = isset($input['count']['end']) && is_string($input['count']['end']) ? trim($input['count']['end']) : '';
            if (!preg_match(CCDF_TIME_REGEX, $c_start) || !preg_match(CCDF_TIME_REGEX, $c_end)) {
                return self::err(__('Count started / ended times must be HHMM (0000-2359).', 'ccdf-logbook'), 422);
            }
            $c_units = isset($input['count']['units']) && is_array($input['count']['units']) ? $input['count']['units'] : array();
            $c_lines = array();
            foreach ($labels as $lab) {
                $v = isset($c_units[$lab]) && (is_string($c_units[$lab]) || is_int($c_units[$lab])) ? trim((string) $c_units[$lab]) : '';
                if (!preg_match('/^\d{1,4}$/', $v)) {
                    return self::err("Count for {$lab} must be a whole number (0-9999).", 422);
                }
                $c_lines[] = "{$lab}: " . (int) $v;
            }
            if (strpos($details, "{$c_start} COUNT\n") !== 0) {
                $block   = "{$c_start} COUNT\nCount Started at: {$c_start}\nCount Ended at: {$c_end}\n" . implode("\n", $c_lines);
                $details = $details === '' ? $block : $block . "\n" . $details;
            }
        }

        // RHU ENTRY form (RHU post only): the block is always rebuilt here from the validated fields.
        if (isset($input['rhu']) && is_array($input['rhu'])) {
            if (!ccdf_is_rhu_post($unit)) {
                return self::err(__('The RHU ENTRY form is only available on the RHU post.', 'ccdf-logbook'), 422);
            }
            $r = function ($k, $max = 150) use ($input) {
                $v = isset($input['rhu'][$k]) && is_string($input['rhu'][$k]) ? $input['rhu'][$k] : '';
                return mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', wp_check_invalid_utf8($v))), 0, $max + 1);
            };
            $f = array(
                'Inmate Name'                          => $r('name', 100),
                'Booking #'                            => $r('booking', 50),
                'Cell #'                               => $r('cell', 50),
                'Date of Placement'                    => $r('date', 10),
                'Time of Placement'                    => $r('time', 4),
                'Admission Type'                       => '',
                'Reason for Admission'                 => $r('reason', 300),
                'Supervisor Housing Inmate'            => $r('supervisor', 100),
                'Tentative Release Date'               => $r('release', 50),
                'Special Medical or Psychiatric Needs' => $r('needs', 300),
            );
            $limits = array('Inmate Name' => 100, 'Booking #' => 50, 'Cell #' => 50, 'Reason for Admission' => 300, 'Supervisor Housing Inmate' => 100, 'Tentative Release Date' => 50, 'Special Medical or Psychiatric Needs' => 300);
            foreach ($limits as $label => $max) {
                if ($f[$label] === '') {
                    return self::err("RHU entry: {$label} is required" . ($label === 'Special Medical or Psychiatric Needs' ? ' (enter None or N/A).' : '.'), 422);
                }
                if (mb_strlen($f[$label]) > $max) {
                    return self::err("RHU entry: {$label} is too long ({$max} characters maximum).", 422);
                }
            }
            if (ccdf_rhu_cells()) {
                $cell = ccdf_rhu_cell_match($f['Cell #']);
                if ($cell === '') {
                    return self::err(__('RHU entry: choose the Cell # from the list (the list may have changed: reload the page).', 'ccdf-logbook'), 422);
                }
                $f['Cell #'] = $cell;
            }
            // One inmate per cell (RHU Roster module): a cell held by someone else on the roster is refused.
            $taken = (string) apply_filters('ccdf_rhu_cell_taken', '', $f['Cell #'], $f['Booking #']);
            if ($taken !== '') {
                return self::err(sprintf(__('RHU entry: %1$s is already assigned to %2$s. Choose another cell.', 'ccdf-logbook'), $f['Cell #'], $taken), 422);
            }
            $pd = ccdf_valid_date($f['Date of Placement']) ? $f['Date of Placement'] : ccdf_mdy_to_db($f['Date of Placement']);
            if (!$pd || !ccdf_valid_date($pd)) {
                return self::err(__('RHU entry: Date of Placement must be a valid date.', 'ccdf-logbook'), 422);
            }
            $f['Date of Placement'] = ccdf_fmt_date($pd);
            if (!preg_match(CCDF_TIME_REGEX, $f['Time of Placement'])) {
                return self::err(__('RHU entry: Time of Placement must be HHMM (0000-2359).', 'ccdf-logbook'), 422);
            }
            $rel = $f['Tentative Release Date'];
            if (strtoupper($rel) === 'TBD') {
                $f['Tentative Release Date'] = 'TBD';
            } else {
                $rd = ccdf_valid_date($rel) ? $rel : ccdf_mdy_to_db($rel);
                if (!$rd || !ccdf_valid_date($rd)) {
                    return self::err(__('RHU entry: Tentative Release Date must be TBD or a valid date.', 'ccdf-logbook'), 422);
                }
                if ($rd < $pd) {
                    return self::err(__('RHU entry: the Tentative Release Date cannot be before the Date of Placement.', 'ccdf-logbook'), 422);
                }
                $f['Tentative Release Date'] = ccdf_fmt_date($rd);
            }
            $picked  = isset($input['rhu']['reasons']) && is_array($input['rhu']['reasons']) ? $input['rhu']['reasons'] : array();
            $reasons = array();
            foreach (ccdf_rhu_reasons() as $code) {
                if (in_array($code, $picked, true)) {
                    $reasons[] = $code;
                }
            }
            if (!$reasons) {
                return self::err(__('RHU entry: check at least one Admission Type.', 'ccdf-logbook'), 422);
            }
            if (in_array('Other', $reasons, true)) {
                $other = $r('other', 100);
                if ($other === '') {
                    return self::err(__('RHU entry: describe the "Other" admission type.', 'ccdf-logbook'), 422);
                }
                if (mb_strlen($other) > 100) {
                    return self::err(__('RHU entry: the "Other" admission type is too long (100 characters maximum).', 'ccdf-logbook'), 422);
                }
                $reasons[array_search('Other', $reasons, true)] = 'Other - ' . $other;
            }
            $f['Admission Type'] = implode(', ', $reasons);
            $block = 'RHU ENTRY';
            foreach ($f as $label => $val) {
                $block .= "\n{$label}: {$val}";
            }
            // The page previews the block inside the details box; drop those preview lines (wherever the
            // officer's cursor left them) and keep only the officer's own remarks.
            $keep = array();
            foreach (explode("\n", $details) as $line) {
                $is_block = trim($line) === 'RHU ENTRY';
                foreach (array_unique(array_merge(ccdf_rhu_labels(), ccdf_rhu_labels_v1())) as $label) {
                    if (strpos($line, $label . ':') === 0) {
                        $is_block = true;
                        break;
                    }
                }
                if (!$is_block) {
                    $keep[] = $line;
                }
            }
            $details = trim(implode("\n", $keep));
            $details = $details === '' ? $block : $block . "\n" . $details;
        }

        // Add-on modules (e.g. RHU Roster's RHU RELEASE) build their own block from fields in the request.
        // Filter: ccdf_insert_log_block( null, $input, $unit, $ts ) returns null (not mine),
        // WP_Error (reject; message shown to the officer) or array( 'block' => text, 'category' => name ).
        $forced_category = '';
        $addon = apply_filters('ccdf_insert_log_block', null, $input, $unit, $ts);
        if (is_wp_error($addon)) {
            return self::err($addon->get_error_message(), 422);
        }
        if (is_array($addon) && isset($addon['block']) && is_string($addon['block']) && trim($addon['block']) !== '') {
            if (isset($input['rhu']) && is_array($input['rhu'])) {
                return self::err(__('Send this form and an RHU ENTRY as separate entries.', 'ccdf-logbook'), 422);
            }
            $block   = trim(str_replace(array("\0", "\r\n", "\r"), array('', "\n", "\n"), wp_check_invalid_utf8($addon['block'])));
            $details = $details === '' ? $block : $block . "\n" . $details;
            $forced_category = isset($addon['category']) && is_string($addon['category']) ? $addon['category'] : '';
        }

        if (!preg_match(CCDF_TIME_REGEX, $entry_time)) {
            return self::err(__('Log time must be HHMM (0000-2359).', 'ccdf-logbook'), 422);
        }
        if ($details === '') {
            return self::err(__('Log details are required.', 'ccdf-logbook'), 422);
        }
        if (mb_strlen($details) > 20000) {
            return self::err(__('Log details are too long (20,000 character limit).', 'ccdf-logbook'), 422);
        }

        $shift = $wpdb->get_row($wpdb->prepare('SELECT id, name FROM `' . CCDF_DB::t('shift_cards') . '` WHERE id = %d AND is_active = 1', $shift_id));
        if (!$shift) {
            return self::err(__('Selected shift card is invalid or inactive.', 'ccdf-logbook'), 422);
        }
        if (!self::post_is_active($unit)) {
            return self::err(__('Selected unit/post is invalid or inactive.', 'ccdf-logbook'), 422);
        }
        $is_rhu_entry = isset($input['rhu']) && is_array($input['rhu']);
        if ($forced_category !== '') {
            $category = $forced_category;               // set by an add-on form (e.g. RHU RELEASE -> RHU)
        } elseif ($is_rhu_entry) {
            $category = CCDF_RHU_CATEGORY;              // RHU ENTRY always files under the RHU category
        } elseif ($category === CCDF_RHU_CATEGORY) {
            return self::err(__('Use the RHU ENTRY button for RHU entries.', 'ccdf-logbook'), 422);
        }
        if ($category === '') {
            $category = CCDF_DEFAULT_CATEGORY;
        }
        $cat = $wpdb->get_row($wpdb->prepare('SELECT category_name FROM `' . CCDF_DB::t('log_categories') . '` WHERE category_name = %s AND is_active = 1', $category));
        if (!$cat) {
            return self::err(__('Selected category is invalid or inactive.', 'ccdf-logbook'), 422);
        }
        // Only supervisors / administrators choose a category. Everyone else gets Routine, or the
        // category of a quick-action button available on their post (or a special button's category).
        if (!CCDF_Auth::ctx()['is_supervisor'] && $category !== CCDF_DEFAULT_CATEGORY && !ccdf_is_button_only_category($category)) {
            $ok = false;
            foreach ((array) $wpdb->get_results($wpdb->prepare('SELECT post_ids FROM `' . CCDF_DB::t('quick_actions') . '` WHERE category = %s AND is_active = 1', $category)) as $qa) {
                if (ccdf_qa_available_on($qa, $unit)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return self::err(__('Only a supervisor can choose the category. Use a quick-action button or leave it as Routine.', 'ccdf-logbook'), 403);
            }
        }

        if ($category === CCDF_LATE_CATEGORY) {
            if (!preg_match(CCDF_TIME_REGEX, $event_time)) {
                return self::err(__('Time of event must be HHMM (0000-2359).', 'ccdf-logbook'), 422);
            }
            $details = "***Late Entry {$event_time}***\n" . $details;
        }

        // PREA Rounds: who is conducting them is required and goes first (shown in red).
        if ($prea_by === '' && preg_match(CCDF_PREA_REGEX, $category)) {
            return self::err(__('Enter who is conducting the PREA Rounds.', 'ccdf-logbook'), 422);
        }
        if ($prea_by !== '') {
            if (mb_strlen($prea_by) > 100) {
                return self::err(__('The PREA Rounds name is too long (100 characters maximum).', 'ccdf-logbook'), 422);
            }
            $marker = "***PREA Rounds conducted***\n{$prea_by}";
            if (strpos($details, $marker) === 0) {
                if (trim(substr($details, strlen($marker))) === '') {
                    return self::err(__('Log details are required.', 'ccdf-logbook'), 422);
                }
            } else {
                $details = $marker . ' ' . $details;
            }
        }

        $ok = $wpdb->insert(CCDF_DB::t('unit_logs'), array(
            'user_id'    => CCDF_Auth::ctx()['id'],     // always from the session, never the payload
            'log_date'   => $log_date,
            'shift'      => $shift->name,               // name snapshot; display uses shift_id join
            'shift_id'   => (int) $shift->id,
            'unit'       => $unit,
            'entry_time' => $entry_time,
            'category'   => $category,
            'details'    => $details,
            'client_uuid'     => $client_uuid !== '' ? $client_uuid : null,
            'offline_sent_at' => $offline ? current_time('mysql') : null,
        ), array('%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s'));

        if ($ok === false) {
            error_log('CCDF insert_log failed: ' . $wpdb->last_error);
            return self::err(__('Could not save the log entry.', 'ccdf-logbook'), 500);
        }
        $id = (int) $wpdb->insert_id;
        do_action('ccdf_log_inserted', $id, $unit, $category);
        return self::no_store(array('success' => true, 'id' => $id, 'entry_time' => $entry_time, 'offline' => $offline));
    }

    /** Active post in an active (or missing) category. Compared in PHP to avoid collation mixing. */
    private static function post_is_active($unit)
    {
        global $wpdb;
        if ($unit === '') {
            return false;
        }
        $p = $wpdb->get_row($wpdb->prepare('SELECT category FROM `' . CCDF_DB::t('post') . '` WHERE unit_name = %s AND is_active = 1', $unit));
        if (!$p) {
            return false;
        }
        $cat_active = $wpdb->get_var($wpdb->prepare('SELECT is_active FROM `' . CCDF_DB::t('post_categories') . '` WHERE category_name = %s', $p->category));
        return $cat_active === null || (int) $cat_active === 1;
    }

    public static function get_logs(WP_REST_Request $req)
    {
        global $wpdb;
        $date     = (string) $req->get_param('date');
        $unit     = trim((string) $req->get_param('unit'));
        $shift_id = (int) $req->get_param('shift_id');
        if (!ccdf_valid_date($date)) {
            return self::err(__('Invalid date.', 'ccdf-logbook'), 422);
        }
        if ($unit === '') {
            return self::no_store(array());
        }
        // Today: every entry for the post. Yesterday: only entries for the same post AND same shift card.
        $prev = DateTime::createFromFormat('!Y-m-d', $date)->modify('-1 day')->format('Y-m-d');
        if ($shift_id > 0) {
            $rows = $wpdb->get_results($wpdb->prepare(
                ccdf_log_select_sql() . ' WHERE l.unit = %s AND (l.log_date = %s OR (l.log_date = %s AND l.shift_id = %d)) ORDER BY l.log_date ASC, l.entry_time ASC, l.id ASC',
                $unit, $date, $prev, $shift_id
            ));
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(ccdf_log_select_sql() . ' WHERE l.log_date = %s AND l.unit = %s ORDER BY l.entry_time ASC, l.id ASC', $date, $unit));
        }
        if ($wpdb->last_error) {
            error_log('CCDF get_logs: ' . $wpdb->last_error);
            return self::err(__('Database error. Please try again or contact an administrator.', 'ccdf-logbook'), 500);
        }
        return self::no_store(ccdf_shape_log_rows($rows));
    }

    /**
     * Previous Post History: the log of the officer's own active post (set on the server, never from the
     * request) between two dates, optionally one shift card and one category. Archived years included.
     */
    public static function get_post_logs(WP_REST_Request $req)
    {
        global $wpdb;
        $unit = ccdf_active_post();
        if ($unit === '') {
            return self::err(__('Choose your post in Active Shift Setup first.', 'ccdf-logbook'), 409);
        }
        $from     = (string) $req->get_param('date_from');
        $to       = (string) ($req->get_param('date_to') ?: $from);
        $category = trim((string) $req->get_param('category'));
        $shift_id = (int) $req->get_param('shift_id');
        if (!ccdf_valid_date($from) || !ccdf_valid_date($to)) {
            return self::err(__('Invalid date.', 'ccdf-logbook'), 422);
        }
        if ($to < $from) {
            return self::err(__('The end date must not be before the start date.', 'ccdf-logbook'), 422);
        }
        if ((int) DateTime::createFromFormat('!Y-m-d', $from)->diff(DateTime::createFromFormat('!Y-m-d', $to))->days > 366) {
            return self::err(__('Date range is too long (366 days maximum).', 'ccdf-logbook'), 422);
        }
        $sql    = ccdf_log_select_sql($from) . ' WHERE l.unit = %s AND l.log_date BETWEEN %s AND %s';
        $params = array($unit, $from, $to);
        if ($shift_id > 0) { $sql .= ' AND l.shift_id = %d'; $params[] = $shift_id; }
        if ($category !== '') { $sql .= ' AND l.category = %s'; $params[] = $category; }
        $sql .= ' ORDER BY l.log_date ASC, l.entry_time ASC, l.id ASC LIMIT 5001';
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params));
        if ($wpdb->last_error) {
            error_log('CCDF get_post_logs: ' . $wpdb->last_error);
            return self::err(__('Database error. Please try again or contact an administrator.', 'ccdf-logbook'), 500);
        }
        if (count($rows) > 5000) {
            return self::err(__('More than 5,000 entries match. Narrow the dates or filters.', 'ccdf-logbook'), 422);
        }
        return self::no_store(array('unit' => $unit, 'rows' => ccdf_shape_log_rows($rows)));
    }

    public static function get_facility_logs(WP_REST_Request $req)
    {
        global $wpdb;
        $from     = (string) ($req->get_param('date_from') ?: $req->get_param('date'));
        $to       = (string) ($req->get_param('date_to') ?: $from);
        $unit     = trim((string) $req->get_param('unit'));
        $category = trim((string) $req->get_param('category'));
        $shift_id = (int) $req->get_param('shift_id');
        if (!ccdf_valid_date($from) || !ccdf_valid_date($to)) {
            return self::err(__('Invalid date.', 'ccdf-logbook'), 422);
        }
        if ($to < $from) {
            return self::err(__('The end date must not be before the start date.', 'ccdf-logbook'), 422);
        }
        $days = (int) DateTime::createFromFormat('!Y-m-d', $from)->diff(DateTime::createFromFormat('!Y-m-d', $to))->days;
        if ($days > 366) {
            return self::err(__('Date range is too long (366 days maximum).', 'ccdf-logbook'), 422);
        }
        $sql    = ccdf_log_select_sql($from) . ' WHERE l.log_date BETWEEN %s AND %s';
        $params = array($from, $to);
        if ($shift_id > 0) { $sql .= ' AND l.shift_id = %d'; $params[] = $shift_id; }
        if ($unit !== '')  { $sql .= ' AND l.unit = %s'; $params[] = $unit; }
        if ($category !== '') { $sql .= ' AND l.category = %s'; $params[] = $category; }
        $sql .= $req->get_param('sort') === 'post'
            ? ' ORDER BY l.log_date ASC, s.sort_order ASC, l.unit ASC, l.entry_time ASC, l.id ASC LIMIT 5001'
            : ' ORDER BY l.log_date ASC, l.entry_time ASC, l.id ASC LIMIT 5001';     // time order (default)

        $rows = $wpdb->get_results($wpdb->prepare($sql, $params));
        if ($wpdb->last_error) {
            error_log('CCDF get_facility_logs: ' . $wpdb->last_error);
            return self::err(__('Database error. Please try again or contact an administrator.', 'ccdf-logbook'), 500);
        }
        if (count($rows) > 5000) {
            return self::err(__('More than 5,000 entries match. Narrow the date range or filters.', 'ccdf-logbook'), 422);
        }
        return self::no_store(ccdf_shape_log_rows($rows));
    }
}
