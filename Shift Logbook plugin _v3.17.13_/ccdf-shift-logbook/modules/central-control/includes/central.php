<?php
/**
 * Central Control module. No page of its own: it works on the Shift Log.
 *   ccdf_app_enqueue          STOP MOVEMENT / COUNT TIME pop-ups on the Shift Log of officers working a Central Control post
 *   ccdf_app_quick_buttons    the fence check button (Central Control posts)
 *   GET  ccdf/v1/central-control        current count times and texts (pop-ups refresh)
 *   POST ccdf/v1/central-control/ack    STOP MOVEMENT / COUNT TIME acknowledged (logged once per event)
 *   POST ccdf/v1/central-control/fence  fence check started / complete
 *   Admin Panel > Central Control       settings (WordPress Administrators only)
 */
if (!defined('ABSPATH')) {
    exit;
}

// ---------------------------------------------------------------- settings
function ccdf_cc_settings()
{
    $def = array(
        'post'         => '',                 // post the entries go to ('' = the officer's post, else first post named like "Central Control")
        'access_posts' => array(),            // posts that get the STOP MOVEMENT / COUNT TIME pop-ups (empty = the Central Control post)
        'intake_posts' => array(),            // posts with the ➕ BOOKING INTAKE pop-up button (used by the Booking Intake module; kept here so the setting keeps its place)
        'count_times'  => array(),            // "HH:MM" (24-hour), in order
        'stop_minutes' => 15,                 // STOP MOVEMENT this many minutes before each count
        'stop_text'    => 'STOP MOVEMENT. Count time is {count_time}. All inmate movement must stop now.',
        'count_text'   => 'COUNT TIME {count_time}. Begin the count now.',
        'sound'        => 1,
        'log_ack'      => 1,                  // write STOP MOVEMENT / COUNT TIME to the Central Control post's log when acknowledged
        'category'     => '',                 // log category for those entries ('' = Count if it exists, else the default)
        'fence_category' => '',               // log category for FENCE CHECK entries ('' = Routine, the logbook default)
    );
    $s = wp_parse_args((array) get_option('ccdf_cc_settings', array()), $def);
    $s['count_times']  = ccdf_cc_clean_times((array) $s['count_times']);
    $s['access_posts'] = array_values(array_filter(array_map('strval', (array) $s['access_posts'])));
    $s['intake_posts'] = array_values(array_filter(array_map('strval', (array) $s['intake_posts'])));
    return $s;
}

/** Valid "HH:MM" times, unique, sorted. */
function ccdf_cc_clean_times($list)
{
    $out = array();
    foreach ($list as $t) {
        $t = trim((string) $t);
        if (preg_match('/^([01]?\d|2[0-3]):?([0-5]\d)$/', $t, $m)) {
            $out[] = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }
    }
    $out = array_values(array_unique($out));
    sort($out);
    return $out;
}

/** The Central Control post: setting, else an active post named exactly "Central Control", else one containing it. */
function ccdf_cc_post()
{
    global $wpdb;
    $set = trim((string) ccdf_cc_settings()['post']);
    if ($set !== '') {
        return $set;
    }
    $name = $wpdb->get_var("SELECT unit_name FROM `" . CCDF_DB::t('post') . "` WHERE is_active = 1 AND unit_name LIKE '%central%'
        ORDER BY (LOWER(TRIM(unit_name)) = 'central control') DESC, sort_order ASC, id ASC LIMIT 1");
    return $name ? (string) $name : 'Central Control';
}

function ccdf_cc_access_posts()
{
    $list = ccdf_cc_settings()['access_posts'];
    return $list ? $list : array(ccdf_cc_post());
}

function ccdf_cc_on_access_post()
{
    return function_exists('ccdf_user_on_posts') && ccdf_user_on_posts(ccdf_cc_access_posts());
}

function ccdf_cc_can_use()
{
    $c = CCDF_Auth::ctx();
    return $c['status'] === 'ok' && empty($c['is_external']) && ccdf_cc_on_access_post();
}

/** Post the entries are written to: the officer's own post when it is a Central Control post, else the Central Control post. */
function ccdf_cc_log_post()
{
    $cur = function_exists('ccdf_active_post') ? ccdf_active_post() : '';
    return ($cur !== '' && in_array($cur, ccdf_cc_access_posts(), true)) ? $cur : ccdf_cc_post();
}

/** Log categories an officer can pick. */
function ccdf_cc_categories()
{
    global $wpdb;
    return (array) $wpdb->get_col('SELECT category_name FROM `' . CCDF_DB::t('log_categories') . '` WHERE is_active = 1 AND officer_visible = 1 ORDER BY sort_order ASC, category_name ASC');
}

/** Category for STOP MOVEMENT / COUNT TIME entries. */
function ccdf_cc_event_category()
{
    $set = (string) ccdf_cc_settings()['category'];
    if ($set !== '') {
        return $set;
    }
    foreach (ccdf_cc_categories() as $c) {
        if (strtolower($c) === 'count') {
            return $c;
        }
    }
    return CCDF_DEFAULT_CATEGORY;
}

/** Category for FENCE CHECK STARTED / COMPLETE entries (default Routine). */
function ccdf_cc_fence_category()
{
    $set = (string) ccdf_cc_settings()['fence_category'];
    return $set !== '' ? $set : CCDF_DEFAULT_CATEGORY;
}

/** Adds an entry to a post's shift log (facility time, the officer's shift card). Returns the new id or WP_Error. */
function ccdf_cc_write_log($unit, $category, $details)
{
    global $wpdb;
    $shift = ccdf_shift_card_for_user();
    if (!$shift) {
        return new WP_Error('ccdf_cc', 'No active shift card is set up in the logbook.');
    }
    $ok = $wpdb->insert(CCDF_DB::t('unit_logs'), array(
        'user_id'    => (int) CCDF_Auth::ctx()['id'],
        'log_date'   => wp_date('Y-m-d'),
        'shift'      => $shift->name,
        'shift_id'   => (int) $shift->id,
        'unit'       => $unit,
        'entry_time' => wp_date('Hi'),
        'category'   => $category,
        'details'    => $details,
    ), array('%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s'));
    if ($ok === false) {
        error_log('CCDF Central Control: log insert failed: ' . $wpdb->last_error);
        return new WP_Error('ccdf_cc', 'Could not save to the shift log.');
    }
    $id = (int) $wpdb->insert_id;
    do_action('ccdf_log_inserted', $id, $unit, $category);
    return $id;
}

/** The fence check in progress: running (bool), started (HHMM), inside, outside, by. */
function ccdf_cc_fence_state()
{
    $f = (array) get_option('ccdf_cc_fence', array());
    $running = !empty($f['running']) && !empty($f['started_ts']) && time() - (int) $f['started_ts'] < 24 * HOUR_IN_SECONDS;   // a check left open for a day is dropped
    return array(
        'running' => $running,
        'started' => $running ? wp_date('Hi', (int) $f['started_ts']) : '',
        'inside'  => $running ? (string) ($f['inside'] ?? '') : '',
        'outside' => $running ? (string) ($f['outside'] ?? '') : '',
        'by'      => $running ? (string) ($f['by'] ?? '') : '',
    );
}

/** What the pop-ups need (also used on the Shift Log page). */
function ccdf_cc_alert_config()
{
    $s = ccdf_cc_settings();
    return array(
        'restUrl'     => esc_url_raw(rest_url('ccdf/v1/')),
        'times'       => $s['count_times'],
        'stopMinutes' => (int) $s['stop_minutes'],
        'stopText'    => (string) $s['stop_text'],
        'countText'   => (string) $s['count_text'],
        'sound'       => (int) $s['sound'],
        'posts'       => ccdf_cc_access_posts(),
        'serverMs'    => (int) round(microtime(true) * 1000),
        'tzOffsetMin' => (int) round(wp_timezone()->getOffset(new DateTime('now')) / 60),
    );
}

// ---------------------------------------------------------------- module
class CCDF_CC
{
    const NS = 'ccdf/v1';

    public static function init()
    {
        add_shortcode('ccdf_central_control', array(__CLASS__, 'shortcode'));   // 1.14.0 page, no longer used
        add_filter('ccdf_log_block_titles', function ($t) {
            return array_merge($t, array('STOP MOVEMENT', 'COUNT TIME', 'FENCE CHECK STARTED', 'FENCE CHECK COMPLETED', 'FENCE CHECK COMPLETE'));
        });
        add_filter('ccdf_log_block_styles', function ($s) {
            return array_merge($s, array('STOP MOVEMENT' => 'yellow', 'COUNT TIME' => 'red', 'FENCE CHECK STARTED' => 'yellow'));
        });
        add_filter('ccdf_standalone_styles', function ($h) {
            $h[] = 'ccdf-central';
            return $h;
        });
        add_filter('ccdf_standalone_scripts', function ($h) {
            $h[] = 'ccdf-cc-alerts';
            $h[] = 'ccdf-cc-shiftlog';
            $h[] = 'ccdf-cc-admin';             // Admin Panel > Central Control on the front-end panel page
            return $h;
        });
        add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('ccdf_app_quick_buttons', array(__CLASS__, 'fence_buttons'), 11);
        add_action('ccdf_app_enqueue', array(__CLASS__, 'enqueue_logbook'));
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('admin_menu', array(__CLASS__, 'menu'), 22);
        add_filter('ccdf_admin_sections', array(__CLASS__, 'admin_section'));
    }

    public static function register_assets()
    {
        wp_register_style('ccdf-central', CCDF_CC_URL . 'assets/central.css', array('ccdf'), CCDF_VERSION);
        wp_register_script('ccdf-cc-alerts', CCDF_CC_URL . 'assets/cc-alerts.js', array(), CCDF_VERSION, true);
        wp_register_script('ccdf-cc-shiftlog', CCDF_CC_URL . 'assets/cc-shiftlog.js', array('ccdf-app', 'ccdf-cc-alerts'), CCDF_VERSION, true);
    }

    // ------------------------------------------------------------------ Shift Log Entry screen
    /** 🧱 FENCE CHECK STARTED / ✅ FENCE CHECK COMPLETED (Central Control posts). */
    public static function fence_buttons()
    {
        // Fence check (Central Control posts): one of the two buttons shows, depending on whether a check is running.
        echo '<button type="button" id="btn-fence-start" class="quick-btn colored hidden" style="' . esc_attr(ccdf_qa_style('#166534')) . '" title="Start a perimeter fence check (logged)">🧱 FENCE CHECK STARTED</button>';
        echo '<button type="button" id="btn-fence-done" class="quick-btn colored hidden" style="' . esc_attr(ccdf_qa_style('#b45309')) . '" title="Finish the perimeter fence check (logged)">✅ FENCE CHECK COMPLETED</button>';
    }

    /** Shift Log page: the CENTRAL CONTROL button and the STOP MOVEMENT / COUNT TIME pop-ups (Central Control posts only). */
    public static function enqueue_logbook()
    {
        if (!wp_script_is('ccdf-cc-button', 'registered')) {
            self::register_assets();
        }
        wp_enqueue_script('ccdf-cc-shiftlog');
        wp_enqueue_style('ccdf-central');     // pop-up styles
        wp_add_inline_script('ccdf-cc-alerts', 'window.CCDF_CC_CFG = ' . wp_json_encode(ccdf_cc_alert_config() + array(
            'nonce'    => wp_create_nonce('wp_rest'),
            'ajaxUrl'  => esc_url_raw(admin_url('admin-ajax.php')),
            'fence'    => ccdf_cc_fence_state(),
        )) . ';', 'before');
    }

    // ------------------------------------------------------------------ [ccdf_central_control] (1.14.0 page)
    /** Central Control no longer has its own page; a page left with the shortcode just points to the Shift Log. */
    public static function shortcode($atts = array())
    {
        $theme = CCDF_Frontend::enqueue_base();
        return '<div class="ccdf" data-theme="' . esc_attr($theme) . '"><div class="container"><div class="card"><h3>Central Control</h3><p>Central Control works on the Shift Log: officers working a Central Control post get the STOP MOVEMENT and COUNT TIME pop-ups there. This page is no longer needed and can be deleted.</p><p><a class="btn btn-secondary" href="' . esc_url(CCDF_Frontend::logbook_url()) . '">📝 Back to Shift Log</a></p></div></div></div>';
    }

    // ------------------------------------------------------------------ REST
    public static function routes()
    {
        $p = array(__CLASS__, 'perm');
        register_rest_route(self::NS, '/central-control', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_get'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/central-control/ack', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_ack'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/central-control/fence', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_fence'), 'permission_callback' => $p));
    }

    public static function perm()
    {
        if (!is_user_logged_in()) {
            return new WP_Error('ccdf_session', 'Session expired. Please log in again.', array('status' => 401));
        }
        if (!ccdf_cc_on_access_post()) {
            return new WP_Error('ccdf_forbidden', 'Central Control is only available on these posts: ' . implode(', ', ccdf_cc_access_posts()) . '.', array('status' => 403));
        }
        return ccdf_cc_can_use() ? true : new WP_Error('ccdf_forbidden', 'You do not have access to Central Control.', array('status' => 403));
    }

    private static function out($data, $status = 200)
    {
        $r = new WP_REST_Response($data, $status);
        $r->header('Cache-Control', 'no-store');
        return $r;
    }

    /** Current count times and texts (the Shift Log refreshes them every 10 minutes). */
    public static function rest_get()
    {
        return self::out(array('success' => true, 'post' => ccdf_cc_log_post(), 'fence' => ccdf_cc_fence_state()) + ccdf_cc_alert_config());
    }

    /**
     * Fence check: action "start" (Officer Inside Perimeter, Officer Outside Perimeter) logs FENCE CHECK STARTED;
     * action "complete" logs FENCE CHECK COMPLETED with the times. One check runs at a time (shared by every station).
     */
    public static function rest_fence(WP_REST_Request $req)
    {
        $in     = (array) $req->get_json_params();
        $action = ($in['action'] ?? '') === 'complete' ? 'complete' : 'start';
        $state  = ccdf_cc_fence_state();
        $c      = CCDF_Auth::ctx();
        $who    = ccdf_formal_name($c['wp_user'], $c['display_name']);
        $post   = ccdf_cc_log_post();
        $clean  = function ($k) use ($in) { return mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', wp_check_invalid_utf8((string) ($in[$k] ?? '')))), 0, 100); };
        if ($action === 'start') {
            if ($state['running']) {
                return self::out(array('success' => false, 'error' => 'A fence check is already running (started ' . $state['started'] . ' by ' . $state['by'] . ').', 'fence' => $state), 409);
            }
            $inside  = $clean('inside');
            $outside = $clean('outside');
            if ($inside === '' || $outside === '') {
                return self::out(array('success' => false, 'error' => 'Enter both the Officer Inside Perimeter and the Officer Outside Perimeter.'), 422);
            }
            $block = "FENCE CHECK STARTED\nOfficer Inside Perimeter: {$inside}\nOfficer Outside Perimeter: {$outside}\nStarted: " . wp_date('Hi') . "\nStarted By: {$who}";
            $id    = ccdf_cc_write_log($post, ccdf_cc_fence_category(), $block);
            if (is_wp_error($id)) {
                return self::out(array('success' => false, 'error' => $id->get_error_message()), 500);
            }
            update_option('ccdf_cc_fence', array('running' => 1, 'started_ts' => time(), 'inside' => $inside, 'outside' => $outside, 'by' => $who, 'post' => $post), false);
            return self::out(array('success' => true, 'id' => $id, 'fence' => ccdf_cc_fence_state()));
        }
        if (!$state['running']) {
            return self::out(array('success' => false, 'error' => 'No fence check is running.', 'fence' => $state), 409);
        }
        $raw   = (array) get_option('ccdf_cc_fence', array());
        $mins  = max(0, (int) floor((time() - (int) ($raw['started_ts'] ?? time())) / 60));
        $block = "FENCE CHECK COMPLETED\nOfficer Inside Perimeter: {$state['inside']}\nOfficer Outside Perimeter: {$state['outside']}\nStarted: {$state['started']}\nCompleted: " . wp_date('Hi')
            . "\nDuration: " . sprintf('%dh %02dm', intdiv($mins, 60), $mins % 60) . "\nCompleted By: {$who}";
        $id = ccdf_cc_write_log((string) ($raw['post'] ?? $post) ?: $post, ccdf_cc_fence_category(), $block);
        if (is_wp_error($id)) {
            return self::out(array('success' => false, 'error' => $id->get_error_message()), 500);
        }
        delete_option('ccdf_cc_fence');
        return self::out(array('success' => true, 'id' => $id, 'fence' => ccdf_cc_fence_state()));
    }

    /** STOP MOVEMENT / COUNT TIME acknowledged: written once per event to the Central Control post's log. */
    public static function rest_ack(WP_REST_Request $req)
    {
        $in   = (array) $req->get_json_params();
        $type = ($in['type'] ?? '') === 'count' ? 'count' : 'stop';
        $time = ccdf_cc_clean_times(array((string) ($in['time'] ?? '')));
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($in['date'] ?? '')) ? (string) $in['date'] : wp_date('Y-m-d');
        $s    = ccdf_cc_settings();
        if (!$time || !in_array($time[0], $s['count_times'], true)) {
            return self::out(array('success' => false, 'error' => 'That count time is no longer set up.'), 422);
        }
        $time = $time[0];
        if (!(int) $s['log_ack']) {
            return self::out(array('success' => true, 'logged' => false));
        }
        $key = 'ccdf_cc_ack_' . md5($type . '|' . $date . '|' . $time);
        $was = get_transient($key);
        if ($was) {
            return self::out(array('success' => true, 'logged' => false, 'already' => $was));
        }
        $c     = CCDF_Auth::ctx();
        $who   = ccdf_formal_name($c['wp_user'], $c['display_name']);
        $count = str_replace(':', '', $time);
        $stop  = gmdate('Hi', strtotime('2000-01-01 ' . $time . ':00') - 60 * (int) $s['stop_minutes']);
        $pairs = $type === 'stop'
            ? array('Count Time' => $count, 'Stop Movement Called' => wp_date('Hi'), 'Scheduled' => $stop . ' (' . (int) $s['stop_minutes'] . ' minutes before count)', 'Called By' => $who)
            : array('Count Time' => $count, 'Count Started' => wp_date('Hi'), 'Called By' => $who);
        $block = $type === 'stop' ? 'STOP MOVEMENT' : 'COUNT TIME';
        foreach ($pairs as $l => $v) {
            $block .= "\n{$l}: {$v}";
        }
        set_transient($key, $who . ' at ' . wp_date('Hi'), 6 * HOUR_IN_SECONDS);
        $id = ccdf_cc_write_log(ccdf_cc_log_post(), ccdf_cc_event_category(), $block);
        if (is_wp_error($id)) {
            delete_transient($key);
            return self::out(array('success' => false, 'error' => $id->get_error_message()), 500);
        }
        return self::out(array('success' => true, 'logged' => true, 'id' => $id));
    }

    // ------------------------------------------------------------------ Admin Panel > Central Control
    public static function menu()
    {
        add_submenu_page('ccdf-logbook', 'Central Control', 'Central Control', 'manage_options', 'admin.php?page=ccdf-logbook&ccdf_s=central');
    }

    public static function admin_section($sections)
    {
        $sections['central'] = array(
            'label'    => '⏱️ Central Control',
            'render'   => array(__CLASS__, 'render_settings'),
            'save'     => array(__CLASS__, 'save_settings'),
            'lb_admin' => false,
        );
        return $sections;
    }

    public static function save_settings()
    {
        if (!ccdf_can_settings()) {
            return 'Only a site administrator or logbook Admin can change the Central Control settings.';
        }
        global $wpdb;
        $before = ccdf_cc_settings();
        $valid  = (array) $wpdb->get_col('SELECT unit_name FROM `' . CCDF_DB::t('post') . '` WHERE is_active = 1');
        $text   = function ($k, $def) {
            $v = trim(sanitize_textarea_field(wp_unslash((string) ($_POST[$k] ?? ''))));
            return $v !== '' ? mb_substr($v, 0, 500) : $def;
        };
        $raw_times = (array) ($_POST['cc_times'] ?? array());
        $times     = ccdf_cc_clean_times(array_map(function ($t) { return sanitize_text_field(wp_unslash((string) $t)); }, $raw_times));
        foreach ($raw_times as $t) {
            $t = trim((string) $t);
            if ($t !== '' && !ccdf_cc_clean_times(array($t))) {
                return 'Count time "' . esc_html($t) . '" is not a valid time (use 24-hour time, e.g. 14:00).';
            }
        }
        $new = array(
            'post'         => in_array($p = sanitize_text_field(wp_unslash((string) ($_POST['cc_post'] ?? ''))), $valid, true) ? $p : '',
            'access_posts' => array_values(array_intersect(array_map(function ($p) { return sanitize_text_field(wp_unslash((string) $p)); }, (array) ($_POST['cc_access_posts'] ?? array())), $valid)),
            'intake_posts' => $before['intake_posts'],   // set in Admin Panel > Booking Intake
            'count_times'  => $times,
            'stop_minutes' => max(1, min(120, (int) ($_POST['cc_stop_minutes'] ?? 15))),
            'stop_text'    => $text('cc_stop_text', $before['stop_text']),
            'count_text'   => $text('cc_count_text', $before['count_text']),
            'sound'        => !empty($_POST['cc_sound']) ? 1 : 0,
            'log_ack'      => !empty($_POST['cc_log_ack']) ? 1 : 0,
            'category'     => sanitize_text_field(wp_unslash((string) ($_POST['cc_category'] ?? ''))),
            'fence_category' => sanitize_text_field(wp_unslash((string) ($_POST['cc_fence_category'] ?? ''))),
        );
        update_option('ccdf_cc_settings', $new, false);
        ccdf_audit('central_control_settings', 'settings', null, array('before' => $before, 'after' => $new));
        return true;
    }

    public static function render_settings()
    {
        global $wpdb;
        $s     = ccdf_cc_settings();
        $posts = (array) $wpdb->get_col("SELECT unit_name FROM `" . CCDF_DB::t('post') . "` WHERE is_active = 1 ORDER BY category ASC, sort_order ASC");
        $cats  = (array) $wpdb->get_col("SELECT category_name FROM `" . CCDF_DB::t('log_categories') . "` WHERE is_active = 1 ORDER BY sort_order ASC");
        $acc   = ccdf_cc_access_posts();
        $times = $s['count_times'] ?: array('');
        wp_enqueue_script('ccdf-cc-admin', CCDF_CC_URL . 'assets/cc-admin.js', array(), CCDF_VERSION, true);
        ?>
        <div class="card">
          <h3>⏱️ Central Control</h3>
          <p class="muted">Officers working a Central Control post get a STOP MOVEMENT pop-up on their Shift Log before each count time, and a COUNT TIME pop-up with an alarm at the count. They also get the 🧱 FENCE CHECK STARTED / ✅ FENCE CHECK COMPLETED button. These settings are for site administrators and logbook Admins.</p>
          <form method="post" action="<?php echo esc_url(CCDF_Admin::url(array('ccdf_s' => 'central'))); ?>" class="addon-settings" id="cc-settings-form">
            <?php CCDF_Admin::hidden('central', 'save'); ?>
            <style>.ccdf .cc-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:2px 12px;max-height:260px;overflow-y:auto;padding:6px 8px;border:1px solid var(--border);border-radius:6px}.ccdf .cc-list .check{font-weight:400;margin:2px 0}.ccdf .cc-times{display:flex;flex-wrap:wrap;gap:10px;margin:6px 0}.ccdf .cc-time{display:inline-flex;align-items:center;gap:4px}.ccdf .cc-time input{width:90px;font-family:monospace;font-weight:700;text-align:center}.ccdf .cc-time button{padding:4px 8px}</style>

            <h4>Count times</h4>
            <p class="muted">Each count time in 24-hour time (e.g. 0600, 1400, 2200). STOP MOVEMENT is called the set number of minutes before each one. Use ➕ to add another time and ✖ to remove one.</p>
            <div class="cc-times" id="cc-times">
              <?php foreach ($times as $t): ?>
                <span class="cc-time"><input type="text" name="cc_times[]" value="<?php echo esc_attr($t !== '' ? str_replace(':', '', $t) : ''); ?>" inputmode="numeric" maxlength="5" pattern="([01]?[0-9]|2[0-3]):?[0-5][0-9]" placeholder="1400" aria-label="Count time (24-hour, e.g. 1400)"><button type="button" class="btn-secondary btn-small" data-cc-remove title="Remove this count time" aria-label="Remove this count time">✖</button></span>
              <?php endforeach; ?>
            </div>
            <button type="button" class="btn-secondary btn-small" id="cc-add-time">➕ Add count time</button>

            <div class="grid-2" style="margin-top:16px;">
              <div class="form-group">
                <label for="cc_stop_minutes">STOP MOVEMENT before each count</label>
                <span><input type="number" id="cc_stop_minutes" name="cc_stop_minutes" min="1" max="120" step="1" value="<?php echo (int) $s['stop_minutes']; ?>" style="width:90px;"> minutes</span>
              </div>
              <div class="form-group">
                <span class="field-label">Alarm</span>
                <label class="check"><input type="checkbox" name="cc_sound" value="1"<?php checked((int) $s['sound'], 1); ?>> Play a sound with the pop-ups (an alarm at count time)</label>
                <label class="check"><input type="checkbox" name="cc_log_ack" value="1"<?php checked((int) $s['log_ack'], 1); ?>> Write STOP MOVEMENT and COUNT TIME to the Central Control post's log when dismissed (once per count)</label>
              </div>
              <div class="form-group">
                <label for="cc_stop_text">STOP MOVEMENT pop-up text</label>
                <textarea id="cc_stop_text" name="cc_stop_text" rows="3" maxlength="500"><?php echo esc_textarea($s['stop_text']); ?></textarea>
                <small class="muted"><code>{count_time}</code> is replaced by the count time (e.g. 1400) and <code>{minutes}</code> by the minutes left.</small>
              </div>
              <div class="form-group">
                <label for="cc_count_text">COUNT TIME pop-up text</label>
                <textarea id="cc_count_text" name="cc_count_text" rows="3" maxlength="500"><?php echo esc_textarea($s['count_text']); ?></textarea>
                <small class="muted"><code>{count_time}</code> is replaced by the count time.</small>
              </div>
            </div>

            <h4>Posts</h4>
            <div class="grid-2">
              <div class="form-group">
                <label for="cc_post">Log STOP MOVEMENT / COUNT TIME on (post)</label>
                <select name="cc_post" id="cc_post"><option value="">Automatic (<?php echo esc_html(ccdf_cc_post()); ?>)</option>
                  <?php foreach ($posts as $p): ?><option value="<?php echo esc_attr($p); ?>"<?php selected($s['post'], $p); ?>><?php echo esc_html($p); ?></option><?php endforeach; ?>
                </select>
                <small class="muted">Entries go to the officer's own post when it is one of the Central Control posts, otherwise to this post.</small>
                <label for="cc_category" style="margin-top:12px;display:block;">Log category for STOP MOVEMENT / COUNT TIME</label>
                <select name="cc_category" id="cc_category"><option value="">Automatic (<?php echo esc_html(ccdf_cc_event_category()); ?>)</option>
                  <?php foreach ($cats as $cat): ?><option value="<?php echo esc_attr($cat); ?>"<?php selected($s['category'], $cat); ?>><?php echo esc_html($cat); ?></option><?php endforeach; ?>
                </select>
                <label for="cc_fence_category" style="margin-top:12px;display:block;">Log category for FENCE CHECK STARTED / COMPLETE</label>
                <select name="cc_fence_category" id="cc_fence_category"><option value="">Default (<?php echo esc_html(CCDF_DEFAULT_CATEGORY); ?>)</option>
                  <?php foreach ($cats as $cat): if ($cat === CCDF_DEFAULT_CATEGORY) { continue; } ?><option value="<?php echo esc_attr($cat); ?>"<?php selected($s['fence_category'], $cat); ?>><?php echo esc_html($cat); ?></option><?php endforeach; ?>
                </select>
              </div>
              <div class="form-group">
                <span class="field-label">Central Control posts (STOP MOVEMENT / COUNT TIME pop-ups)</span>
                <div class="cc-list">
                  <?php foreach ($posts as $p): ?>
                    <label class="check"><input type="checkbox" name="cc_access_posts[]" value="<?php echo esc_attr($p); ?>"<?php checked(in_array($p, $acc, true)); ?>> <?php echo esc_html($p); ?></label>
                  <?php endforeach; ?>
                </div>
                <small class="muted">Officers working a checked post get the pop-ups on their Shift Log. None checked = the post on the left only.</small>
              </div>
            </div>
            <button type="submit">💾 Save Central Control settings</button>
          </form>
        </div>
        <?php
    }
}
