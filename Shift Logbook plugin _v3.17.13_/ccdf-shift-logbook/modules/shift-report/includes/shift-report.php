<?php
/**
 * CCDF End of Shift Report module.
 *   ccdf_app_tabs / ccdf_app_tab_panels   the "📄 End of Shift Report" tab on the Shift Log (chosen users only)
 *   GET  ccdf/v1/shift-report             this shift's report: shift, form lists, what has been entered
 *   POST ccdf/v1/shift-report/stage       save one stage (Beginning Count, Housing Rounds, ...)
 *   POST ccdf/v1/shift-report/reset       clear one stage
 *   Admin Panel > Shift Report            who can use it and the lines on the form (site administrators and logbook Admins)
 *
 * One report per shift (shift date + shift card), shared by everyone allowed to use it. It is kept in one
 * option (ccdf_sr_YYYYMMDD_<card id>) that is deleted 30 minutes after the shift ends: on the next request
 * and by an hourly clean-up.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Minutes after the end of the shift when the report clears. */
define('CCDF_SR_CLEAR_MINUTES', 30);

/** The editable lists on the form: key => array(title, what one line is, has "In total"). */
function ccdf_sr_lists()
{
    return array(
        'counts'    => array('Count lines (Beginning Count and Ending Count)', 'Count line', true),
        'rounds'    => array('Housing Rounds locations', 'Location', false, true),   // 4th: has default notes
        'areas'     => array('Areas of Responsibility', 'Area', false, true),         // default notes too
        'tools'     => array('Tool/Equipment Verifications', 'Location', false),
        'detectors' => array('Metal Detectors', 'Location', false),
    );
}

/** Settings as first installed (the lines of the paper End of Shift Report, rev. 9/17/2025). */
function ccdf_sr_defaults()
{
    $rows = function ($labels, $total = false) {
        return array_map(function ($l) use ($total) {
            return $total ? array('label' => $l, 'active' => 1, 'total' => 1) : array('label' => $l, 'active' => 1);
        }, $labels);
    };
    return array(
        'ranks'         => array(),                        // ranks (rank_field values) that can use it
        'emails'        => array(),                        // who "Email Report" sends to
        'title'         => 'END OF SHIFT REPORT',
        'revision'      => 'rev. 9/17/2025',
        'counts'        => array_map(function ($r) { $r['zero'] = $r['label'] === 'CITRUS' ? 0 : 1; return $r; }, $rows(array('CITRUS', 'USMS', 'OTHER', 'JUVENILES'), true)),
        'monitor_lines' => 2,                               // Count Monitoring lines (Count Time / Count Observed By)
        'rounds'        => $rows(array('C', 'D', 'E', 'F', 'H', 'MEDICAL')),
        'areas'         => $rows(array('Central Control Seals', "10-1D's in RHU", 'First Appearance', 'Facility Cameras', 'CIRT BOX Inventories', 'Kitchen')),
        'tools'         => $rows(array('KITCHEN', 'CENTRAL', 'CAGE')),
        'detectors'     => $rows(array('INTAKE', 'CHECKPOINT')),
    );
}

function ccdf_sr_settings()
{
    $s = get_option('ccdf_sr_settings', array());
    return wp_parse_args(is_array($s) ? $s : array(), ccdf_sr_defaults());
}

/** Is a count line "blank = 0" (shown with a 0 placeholder)? Older saved lists: every line but the first. */
function ccdf_sr_count_zero($r, $i)
{
    return array_key_exists('zero', (array) $r) ? !empty($r['zero']) : $i > 0;
}

/** Labels of one list ($active_only: lines switched off are left out). */
function ccdf_sr_labels($list, $active_only = true)
{
    $out = array();
    foreach ((array) (ccdf_sr_settings()[$list] ?? array()) as $r) {
        if (!$active_only || !empty($r['active'])) {
            $out[] = (string) $r['label'];
        }
    }
    return $out;
}

/** Default notes of each Housing Rounds location or Area of Responsibility (label => text), pre-filled in its Notes. */
function ccdf_sr_narratives($list = 'rounds')
{
    $out = array();
    foreach ((array) (ccdf_sr_settings()[$list] ?? array()) as $r) {
        if (!empty($r['active'])) {
            $out[(string) $r['label']] = (string) ($r['narrative'] ?? '');
        }
    }
    return $out;
}

/** Recipients of "Email Report" (valid addresses only). */
function ccdf_sr_emails()
{
    return array_values(array_filter(array_map('trim', (array) ccdf_sr_settings()['emails']), 'is_email'));
}

/** Can the signed-in user use the Shift Report tab? */
function ccdf_sr_can_use()
{
    if (!is_user_logged_in()) {
        return false;
    }
    $c = CCDF_Auth::ctx();
    if ($c['status'] !== 'ok') {
        return false;
    }
    if (!empty($c['is_admin'])) {
        return true;
    }
    if (!empty($c['is_external'])) {
        return false;
    }
    // By rank only, as set in Admin Panel > Shift Report.
    $s    = ccdf_sr_settings();
    $rank = strtolower(trim(ccdf_user_rank($c['wp_user']->ID)));
    if ($rank === '') {
        return false;
    }
    $opts = ccdf_rank_options();
    foreach ((array) $s['ranks'] as $r) {
        if (strtolower((string) $r) === $rank || strtolower((string) ($opts[$r] ?? '')) === $rank) {
            return true;
        }
    }
    return false;
}

/**
 * This user's shift: the shift card chosen on the Shift Log setup screen, and the date that shift started.
 * The shift runs from the card's start time to its end time (next day for a night card).
 * Returns null without a shift card.
 */
function ccdf_sr_shift($at = null, $card = null)
{
    $card = $card ?: ccdf_shift_card_for_user();
    if (!$card) {
        return null;
    }
    $tz   = wp_timezone();
    $now  = $at instanceof DateTimeImmutable ? $at : new DateTimeImmutable('now', $tz);   // $at: for testing
    // The report's date is the date the shift STARTED:
    //  - a day card (e.g. 0600-1800) is always today's date (facility time);
    //  - a night card (e.g. 1800-0600) is yesterday's date in the early hours (until 30 minutes after it ends),
    //    otherwise today's: the 1800-0600 shift that ends 12/16 is the 12/15 shift.
    $today = $now->format('Y-m-d');
    $day   = $today;
    $night = (string) $card->end_time <= (string) $card->start_time;
    if ($night) {
        $end_today = new DateTimeImmutable($today . ' ' . $card->end_time, $tz);
        if ($now < $end_today->modify('+' . CCDF_SR_CLEAR_MINUTES . ' minutes')) {
            $day = $now->modify('-1 day')->format('Y-m-d');
        }
    }
    $start = new DateTimeImmutable($day . ' ' . $card->start_time, $tz);
    $end   = new DateTimeImmutable($day . ' ' . $card->end_time, $tz);
    if ($end <= $start) {
        $end = $end->modify('+1 day');
    }
    $pick = array($day, $start, $end);
    list($day, $start, $end) = $pick;
    $clears = $end->modify('+' . CCDF_SR_CLEAR_MINUTES . ' minutes');
    return array(
        'card_id'   => (int) $card->id,
        'card'      => (string) $card->name,
        'date'      => $day,
        'date_fmt'  => ccdf_fmt_date($day),
        'start'     => $start->format('Hi'),
        'end'       => $end->format('Hi'),
        'start_ts'  => $start->getTimestamp(),
        'end_ts'    => $end->getTimestamp(),
        'clears_ts' => $clears->getTimestamp(),
        'clears'    => $clears->format('m/d/Y Hi'),
        'key'       => 'ccdf_sr_' . str_replace('-', '', $day) . '_' . (int) $card->id,
    );
}

/**
 * Fence checks logged by Central Control during the shift (FENCE CHECK STARTED / COMPLETED entries), oldest first:
 * array of array('id', 'inside', 'outside', 'start', 'end' ('' while still running), 'date').
 */
function ccdf_sr_fence_checks($shift)
{
    global $wpdb;
    $d1   = $shift['date'];
    $d2   = wp_date('Y-m-d', $shift['end_ts']);
    $rows = (array) $wpdb->get_results($wpdb->prepare(
        'SELECT id, log_date, entry_time, details FROM `' . CCDF_DB::t('unit_logs') . "` WHERE is_voided = 0 AND log_date IN (%s, %s) AND details LIKE 'FENCE CHECK%%' ORDER BY log_date ASC, entry_time ASC, id ASC",
        $d1, $d2
    ));
    $tz     = wp_timezone();
    $checks = array();
    $open   = null;
    foreach ($rows as $r) {
        $t  = preg_replace('/\D/', '', (string) $r->entry_time);
        $at = DateTimeImmutable::createFromFormat('Y-m-d Hi', $r->log_date . ' ' . substr(str_pad($t, 4, '0', STR_PAD_LEFT), 0, 4), $tz);
        if (!$at || $at->getTimestamp() < $shift['start_ts'] || $at->getTimestamp() > $shift['end_ts']) {
            continue;   // outside this shift
        }
        $lines = explode("\n", str_replace("\r", '', (string) $r->details));
        $f     = array();
        foreach (array_slice($lines, 1) as $l) {
            if (preg_match('/^([^:]{1,40}):\s*(.*)$/', $l, $m)) {
                $f[trim($m[1])] = trim($m[2]);
            }
        }
        $title = strtoupper(trim($lines[0]));
        $c = array('id' => (int) $r->id, 'inside' => $f['Officer Inside Perimeter'] ?? '', 'outside' => $f['Officer Outside Perimeter'] ?? '',
            'start' => $f['Started'] ?? '', 'end' => '', 'date' => ccdf_fmt_date($r->log_date));
        if ($title === 'FENCE CHECK STARTED') {
            $open = $c;
        } elseif (strpos($title, 'FENCE CHECK COMPLETE') === 0) {
            $c['end'] = $f['Completed'] ?? '';
            $checks[] = $c;
            $open     = null;
        }
    }
    if ($open) {
        $checks[] = $open;   // still running
    }
    return $checks;
}

/** The saved report of a shift (empty when none, or when it has cleared). */
function ccdf_sr_load($shift)
{
    $d = get_option($shift['key'], array());
    if (!is_array($d) || empty($d['expires'])) {
        return array('stages' => array());
    }
    if ((int) $d['expires'] <= time()) {
        delete_option($shift['key']);
        return array('stages' => array());
    }
    return $d + array('stages' => array());
}

function ccdf_sr_store($shift, $data)
{
    $data['expires'] = (int) $shift['clears_ts'];
    $data['date']    = $shift['date'];
    $data['card_id'] = $shift['card_id'];
    update_option($shift['key'], $data, false);
}

/** Deletes every report whose shift ended more than 30 minutes ago. */
function ccdf_sr_sweep()
{
    global $wpdb;
    $names = (array) $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'ccdf\\_sr\\_2%'");
    foreach ($names as $n) {
        $d = get_option($n);
        if (!is_array($d) || empty($d['expires']) || (int) $d['expires'] <= time()) {
            delete_option($n);
        }
    }
}

class CCDF_SR
{
    const NS = 'ccdf/v1';

    /** The stages of the report, in order: key => tab label. */
    const STAGES = array(
        'begin'   => '🔢 Beginning Count',
        'rounds'  => '🏠 Housing Rounds',
        'areas'   => '🛡️ Areas of Responsibility',
        'fence'   => '🧱 Fence Check',
        'monitor' => '👁️ Count Monitoring',
        'end'     => '🔢 Ending Count',
        'booking' => '🧮 Booking Numbers',
        'notes'   => '📝 Notes & Sign-off',
    );

    public static function init()
    {
        add_filter('ccdf_standalone_styles', function ($h) {
            $h[] = 'ccdf-sr';
            return $h;
        });
        add_filter('ccdf_standalone_scripts', function ($h) {
            $h[] = 'ccdf-sr';
            $h[] = 'ccdf-sr-admin';             // Admin Panel > Shift Report on the front-end panel page
            return $h;
        });
        add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('ccdf_app_tabs', array(__CLASS__, 'tab_button'));
        add_filter('ccdf_app_tab_labels', function ($t) {
            // In Admin Panel > Appearance > Tab order, before Facility Overview.
            $out = array();
            foreach ($t as $k => $v) {
                if ($k === 'overview') {
                    $out['shiftreport'] = '📄 End of Shift Report';
                }
                $out[$k] = $v;
            }
            return $out + array('shiftreport' => '📄 End of Shift Report');
        });
        add_action('ccdf_app_tab_panels', array(__CLASS__, 'tab_panel'));
        add_action('ccdf_app_enqueue', array(__CLASS__, 'enqueue_app'));
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_filter('ccdf_admin_sections', array(__CLASS__, 'admin_section'));
        add_action('admin_menu', array(__CLASS__, 'menu'), 24);
        // Hourly clean-up of reports whose shift has ended.
        add_action('ccdf_sr_sweep', 'ccdf_sr_sweep');
        if (!wp_next_scheduled('ccdf_sr_sweep')) {
            wp_schedule_event(time() + 300, 'hourly', 'ccdf_sr_sweep');
        }
    }

    public static function register_assets()
    {
        wp_register_style('ccdf-sr', CCDF_SR_URL . 'assets/shift-report.css', array('ccdf'), CCDF_VERSION);
        wp_register_script('ccdf-sr', CCDF_SR_URL . 'assets/shift-report.js', array('ccdf-app'), CCDF_VERSION, true);
        wp_register_script('ccdf-sr-admin', CCDF_SR_URL . 'assets/shift-report-admin.js', array(), CCDF_VERSION, true);
    }

    // ------------------------------------------------------------------ Shift Log tab
    public static function tab_button()
    {
        if (ccdf_sr_can_use()) {
            echo '<button type="button" id="btn-tab-shiftreport" class="tab-btn" data-tab="shiftreport">📄 End of Shift Report</button>';
        }
    }

    public static function tab_panel()
    {
        if (ccdf_sr_can_use()) {
            echo '<div id="tab-shiftreport" class="card tab-content hidden"><div id="sr-root"><p class="muted">Loading the Shift Report&hellip;</p></div></div>';
        }
    }

    public static function enqueue_app()
    {
        if (!ccdf_sr_can_use()) {
            return;
        }
        if (!wp_script_is('ccdf-sr', 'registered')) {
            self::register_assets();
        }
        wp_enqueue_style('ccdf-sr');
        wp_enqueue_script('ccdf-sr');
        wp_add_inline_script('ccdf-sr', 'window.CCDF_SR = ' . wp_json_encode(array(
            'stages'  => self::STAGES,
            'clearMinutes' => CCDF_SR_CLEAR_MINUTES,
            'pdfLib'  => CCDF_URL . 'modules/booking-intake/assets/vendor/pdf-lib.min.js?ver=1.17.1',
        )) . ';', 'before');
    }

    // ------------------------------------------------------------------ REST
    public static function routes()
    {
        $p = array(__CLASS__, 'perm');
        register_rest_route(self::NS, '/shift-report', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_get'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/shift-report/stage', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_stage'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/shift-report/reset', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_reset'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/shift-report/email', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_email'), 'permission_callback' => $p));
    }

    public static function perm()
    {
        if (!is_user_logged_in()) {
            return new WP_Error('ccdf_session', 'Session expired. Please log in again.', array('status' => 401));
        }
        return ccdf_sr_can_use() ? true : new WP_Error('ccdf_forbidden', 'You do not have access to the Shift Report.', array('status' => 403));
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

    /** What the tab needs: the shift, the lines on the form and what has been entered so far. */
    private static function state($shift)
    {
        $s    = ccdf_sr_settings();
        $data = ccdf_sr_load($shift);
        $c    = CCDF_Auth::ctx();
        $counts = array();
        foreach (array_values((array) $s['counts']) as $i => $r) {
            if (!empty($r['active'])) {
                $counts[] = array('label' => (string) $r['label'], 'total' => !empty($r['total']), 'zero' => ccdf_sr_count_zero($r, $i));
            }
        }
        return array(
            'success'  => true,
            'shift'    => array_intersect_key($shift, array_flip(array('card', 'date', 'date_fmt', 'start', 'end', 'clears', 'clears_ts'))),
            'now'      => time(),
            'facility' => (string) CCDF_Settings::opt('facility_name'),
            'title'    => (string) $s['title'],
            'revision' => (string) $s['revision'],
            'user'     => ccdf_formal_name($c['wp_user'], $c['display_name']),
            'form'     => array(
                'counts'    => $counts,
                'rounds'    => ccdf_sr_labels('rounds'),
                'narratives' => (object) ccdf_sr_narratives(),
                'area_notes' => (object) ccdf_sr_narratives('areas'),
                'areas'     => ccdf_sr_labels('areas'),
                'tools'     => ccdf_sr_labels('tools'),
                'detectors' => ccdf_sr_labels('detectors'),
                'monitor'   => max(1, min(6, (int) $s['monitor_lines'])),
            ),
            'fences'   => ccdf_sr_fence_checks($shift),
            'email'    => array('to' => ccdf_sr_emails(), 'from' => $c['wp_user']->user_email),
            'stages'   => (object) $data['stages'],
        );
    }

    public static function rest_get()
    {
        ccdf_sr_sweep();
        $shift = ccdf_sr_shift();
        if (!$shift) {
            return self::fail('There is no shift card. Choose your shift on the Shift Log setup screen.', 409);
        }
        return self::out(self::state($shift));
    }

    /** The shift the request was made for must still be this user's shift (a report never lands on another shift). */
    private static function check_shift($in)
    {
        $shift = ccdf_sr_shift();
        if (!$shift) {
            return new WP_Error('noshift', 'There is no shift card. Choose your shift on the Shift Log setup screen.');
        }
        if ((string) ($in['date'] ?? '') !== $shift['date'] || (string) ($in['card'] ?? '') !== $shift['card']) {
            return new WP_Error('shift', 'Your shift has changed (or its report has cleared). Reload the Shift Report and enter it again.');
        }
        if (time() >= (int) $shift['clears_ts']) {
            return new WP_Error('shift', 'This shift\'s report has cleared.');
        }
        return $shift;
    }

    private static function text($v, $max, $multi = false)
    {
        $v = is_scalar($v) ? (string) $v : '';
        $v = wp_check_invalid_utf8($v);
        $v = $multi ? trim(preg_replace("/\r\n?/", "\n", $v)) : trim(preg_replace('/[\r\n\t]+/', ' ', $v));
        return mb_substr($v, 0, $max);
    }

    /** A whole number 0-99999 or '' (blank). Returns null when it is something else. */
    private static function num($v)
    {
        $v = trim(is_scalar($v) ? (string) $v : '');
        if ($v === '') {
            return '';
        }
        return preg_match('/^\d{1,5}$/', $v) ? (int) $v : null;
    }

    /** A time HHMM or ''. Returns null when it is something else. */
    private static function hhmm($v)
    {
        $v = trim(is_scalar($v) ? (string) $v : '');
        if ($v === '') {
            return '';
        }
        return preg_match(CCDF_TIME_REGEX, $v) ? $v : null;
    }

    /** Checks and cleans one stage's values. Returns array(values, total|null) or an error message. */
    private static function clean_stage($stage, $in, $ctx = null)
    {
        $s     = ccdf_sr_settings();
        $total = null;
        $out   = array();
        switch ($stage) {
            case 'begin':
            case 'end':
                $total = 0;
                foreach (array_values((array) $s['counts']) as $i => $r) {
                    if (empty($r['active'])) {
                        continue;
                    }
                    $n = self::num($in[$r['label']] ?? '');
                    if ($n === '' && ccdf_sr_count_zero($r, $i)) {
                        $n = 0;   // shown with a 0 placeholder: blank means none
                    }
                    if ($n === null || $n === '') {
                        return 'Enter the ' . $r['label'] . ' count (a whole number, 0 if none).';
                    }
                    $out[$r['label']] = $n;
                    if (!empty($r['total'])) {
                        $total += $n;
                    }
                }
                break;
            case 'rounds':
                foreach (ccdf_sr_labels('rounds') as $l) {
                    $row = (array) ($in[$l] ?? array());
                    $out[$l] = array('checked' => !empty($row['checked']), 'notes' => self::text($row['notes'] ?? '', 200));
                }
                break;
            case 'areas':
                foreach (ccdf_sr_labels('areas') as $l) {
                    $row = (array) ($in['areas'][$l] ?? array());
                    $out['areas'][$l] = array('checked' => !empty($row['checked']), 'notes' => self::text($row['notes'] ?? '', 200));
                }
                foreach (array('tools', 'detectors') as $k) {
                    foreach (ccdf_sr_labels($k) as $l) {
                        $out[$k][$l] = !empty($in[$k][$l]);
                    }
                }
                break;
            case 'fence':
                if (!empty($in['none'])) {
                    // "No Fence Check Conducted": a reason is required.
                    $out['none']   = true;
                    $out['reason'] = self::text($in['reason'] ?? '', 300);
                    if (mb_strlen($out['reason']) < 3) {
                        return 'Enter the reason no fence check was conducted.';
                    }
                    break;
                }
                // Which of the shift's Central Control fence checks goes on the form (0 = the latest).
                $out['check'] = max(0, (int) ($in['check'] ?? 0));
                break;
            case 'monitor':
                $out['monitor'] = array();
                for ($i = 0; $i < max(1, min(6, (int) $s['monitor_lines'])); $i++) {
                    $row = (array) ($in['monitor'][$i] ?? array());
                    $t   = self::hhmm($row['time'] ?? '');
                    if ($t === null) {
                        return 'Count ' . ($i + 1) . ': Count Time must be HHMM (0000-2359).';
                    }
                    $out['monitor'][] = array('time' => $t, 'by' => self::text($row['by'] ?? '', 100));
                }
                break;
            case 'booking':
                foreach (array('intakes' => 'Intakes', 'releases' => 'Releases', 'late' => 'Intakes not completed within 8 hours', 'over8' => 'Inmates Housed in Booking over 8 hours') as $k => $label) {
                    $n = self::num($in[$k] ?? '');
                    if ($n === null) {
                        return $label . ' must be a whole number.';
                    }
                    $out[$k] = $n === '' ? 0 : $n;   // blank = 0
                }
                $out['late_reason']  = self::text($in['late_reason'] ?? '', 300);
                $out['over8_reason'] = self::text($in['over8_reason'] ?? '', 300);
                $out['diff_reason']  = self::text($in['diff_reason'] ?? '', 300);
                if ((int) $out['late'] > 0 && $out['late_reason'] === '') {
                    return 'Enter the Reason for the intakes not completed within 8 hours.';
                }
                if ((int) $out['over8'] > 0 && $out['over8_reason'] === '') {
                    return 'Enter the Reason for the inmates housed in Booking over 8 hours.';
                }
                // Totals Match: Beginning Count TOTAL + Intakes must equal Ending Count TOTAL + Releases.
                if ($ctx) {
                    $b = $ctx['stages']['begin']['total'] ?? null;
                    $e = $ctx['stages']['end']['total'] ?? null;
                    if ($b !== null && $e !== null && (int) $b + (int) $out['intakes'] !== (int) $e + (int) $out['releases'] && $out['diff_reason'] === '') {
                        return 'The totals do not match (Beginning ' . (int) $b . ' + Intakes ' . (int) $out['intakes'] . ' = ' . ((int) $b + (int) $out['intakes'])
                            . '; Ending ' . (int) $e . ' + Releases ' . (int) $out['releases'] . ' = ' . ((int) $e + (int) $out['releases']) . '). Enter the reason for the difference.';
                    }
                }
                break;
            case 'notes':
                $out['notes']      = self::text($in['notes'] ?? '', 5000, true);   // hard cap; the screen checks that it fits the one-page form
                break;
            default:
                return 'Unknown part of the report.';
        }
        return array($out, $total);
    }

    public static function rest_stage(WP_REST_Request $req)
    {
        $in    = (array) $req->get_json_params();
        $shift = self::check_shift($in);
        if (is_wp_error($shift)) {
            return self::fail($shift->get_error_message(), 409);
        }
        $stage = (string) ($in['stage'] ?? '');
        if (!isset(self::STAGES[$stage])) {
            return self::fail('Unknown part of the report.');
        }
        $data = ccdf_sr_load($shift);
        $r    = self::clean_stage($stage, (array) ($in['values'] ?? array()), $data);
        if (is_string($r)) {
            return self::fail($r);
        }
        $c    = CCDF_Auth::ctx();
        $data['stages'][$stage] = array(
            'values' => $r[0],
            'total'  => $r[1],
            'by'     => ccdf_formal_name($c['wp_user'], $c['display_name']),
            'at'     => wp_date('Hi'),
        );
        ccdf_sr_store($shift, $data);
        ccdf_audit('shift_report_stage', 'shift_report', null, array('stage' => $stage, 'date' => $shift['date'], 'card' => $shift['card']));
        return self::out(self::state($shift));
    }

    public static function rest_reset(WP_REST_Request $req)
    {
        $in    = (array) $req->get_json_params();
        $shift = self::check_shift($in);
        if (is_wp_error($shift)) {
            return self::fail($shift->get_error_message(), 409);
        }
        $stage = (string) ($in['stage'] ?? '');
        if ($stage !== 'all' && !isset(self::STAGES[$stage])) {
            return self::fail('Unknown part of the report.');
        }
        $data = ccdf_sr_load($shift);
        if ($stage === 'all') {
            // Reset Entire Report: every tab except Fence Check, which comes from Central Control.
            $data['stages'] = isset($data['stages']['fence']) ? array('fence' => $data['stages']['fence']) : array();
        } else {
            unset($data['stages'][$stage]);
        }
        ccdf_sr_store($shift, $data);
        ccdf_audit('shift_report_reset', 'shift_report', null, array('stage' => $stage, 'date' => $shift['date'], 'card' => $shift['card']));
        return self::out(self::state($shift));
    }

    /**
     * Email Report: the PDF made in the browser (base64), sent to the recipients set in Admin Panel > Shift Report,
     * from the signed-in user (From and Reply-To).
     */
    public static function rest_email(WP_REST_Request $req)
    {
        $in    = (array) $req->get_json_params();
        $shift = self::check_shift($in);
        if (is_wp_error($shift)) {
            return self::fail($shift->get_error_message(), 409);
        }
        $to = ccdf_sr_emails();
        if (!$to) {
            return self::fail('No email recipients are set. An administrator can add them in Admin Panel > Shift Report.');
        }
        $c    = CCDF_Auth::ctx();
        $user = $c['wp_user'];
        $lock = 'ccdf_sr_mail_' . (int) $user->ID;
        if (get_transient($lock)) {
            return self::fail('The report was just emailed. Wait a minute before sending it again.', 429);
        }
        $pdf = base64_decode((string) ($in['pdf'] ?? ''), true);
        if ($pdf === false || strlen($pdf) < 200 || strlen($pdf) > 5 * MB_IN_BYTES || strncmp($pdf, '%PDF', 4) !== 0) {
            return self::fail('The report PDF could not be made. Reload the page and try again.');
        }
        $name = ccdf_formal_name($user, $c['display_name']);
        $from = (string) $user->user_email;
        if (!is_email($from)) {
            return self::fail('Your account has no email address to send from.');
        }
        $label = 'End of Shift Report ' . $shift['date_fmt'] . ' ' . $shift['card'];
        // A folder of its own, so the attachment keeps a clean name ("End of Shift Report (12-15-2026 C-Card (0600-1800)).pdf").
        $dir  = trailingslashit(get_temp_dir()) . 'ccdf-sr-' . wp_generate_password(12, false);
        $file = $dir . '/End of Shift Report (' . str_replace('/', '-', $shift['date_fmt']) . ' ' . preg_replace('/[\\\\\/:*?"<>|]/', '', $shift['card']) . ').pdf';
        if (!wp_mkdir_p($dir) || file_put_contents($file, $pdf) === false) {
            return self::fail('The report could not be attached (temporary folder not writable).', 500);
        }
        $note = self::text($in['message'] ?? '', 2000, true);
        $body = $label . "\n" . CCDF_Settings::opt('facility_name') . "\n\nSent by " . $name . ' (' . $from . ').'
            . ($note !== '' ? "\n\n" . $note : '') . "\n\nThe report is attached as a PDF.";
        $clean   = function ($v) { return trim(str_replace(array("\r", "\n", '"', '<', '>'), ' ', (string) $v)); };
        $headers = array('From: "' . $clean($name) . '" <' . $from . '>', 'Reply-To: "' . $clean($name) . '" <' . $from . '>');
        $err     = '';
        $catch   = function ($e) use (&$err) { $err = $e->get_error_message(); };
        add_action('wp_mail_failed', $catch);
        $ok = wp_mail($to, $label, $body, $headers, array($file));
        remove_action('wp_mail_failed', $catch);
        @unlink($file);
        @rmdir($dir);
        ccdf_audit('shift_report_email', 'shift_report', null, array('date' => $shift['date'], 'card' => $shift['card'], 'to' => $to, 'sent' => (bool) $ok));
        if (!$ok) {
            return self::fail('The email could not be sent' . ($err !== '' ? ': ' . $err : '.') . ' Download the report and send it yourself.', 500);
        }
        set_transient($lock, 1, MINUTE_IN_SECONDS);
        return self::out(array('success' => true, 'to' => $to));
    }

    // ------------------------------------------------------------------ Admin Panel > Shift Report
    public static function menu()
    {
        add_submenu_page('ccdf-logbook', 'Shift Report', 'Shift Report', 'manage_options', 'admin.php?page=ccdf-logbook&ccdf_s=shiftreport');
    }

    public static function admin_section($sections)
    {
        $sections['shiftreport'] = array(
            'label'    => '📄 End of Shift Report',
            'render'   => array(__CLASS__, 'render_settings'),
            'save'     => array(__CLASS__, 'save_settings'),
            'lb_admin' => true,
        );
        return $sections;
    }

    /** Saves the Shift Report settings. Returns true or an error message. */
    public static function save_settings()
    {
        global $wpdb;
        $before = ccdf_sr_settings();
        $new    = $before;
        $new['ranks'] = array_values(array_intersect(array_map(function ($v) { return sanitize_text_field(wp_unslash((string) $v)); }, (array) ($_POST['sr_ranks'] ?? array())), array_map('strval', array_keys(ccdf_rank_options()))));
        $emails = array();
        foreach (preg_split('/[\s,;]+/', (string) wp_unslash($_POST['sr_emails'] ?? '')) as $e) {
            $e = sanitize_email($e);
            if ($e === '') {
                continue;
            }
            if (!is_email($e)) {
                return '"' . $e . '" is not a valid email address.';
            }
            $emails[strtolower($e)] = $e;
        }
        $new['emails'] = array_values($emails);
        $new['monitor_lines'] = max(1, min(6, (int) ($_POST['sr_monitor_lines'] ?? 2)));
        unset($new['roles'], $new['users'], $new['supervisors'], $new['fences']);
        $new['title']       = mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['sr_title'] ?? ''))), 0, 80) ?: 'END OF SHIFT REPORT';
        $new['revision']    = mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['sr_revision'] ?? ''))), 0, 40);
        foreach (ccdf_sr_lists() as $key => $meta) {
            $rows = array();
            $seen = array();
            foreach ((array) ($_POST['sr_list'][$key] ?? array()) as $r) {
                $r = (array) $r;
                if (!empty($r['deleted'])) {
                    continue;
                }
                $label = mb_substr(sanitize_text_field(wp_unslash((string) ($r['label'] ?? ''))), 0, 60);
                if ($label === '') {
                    continue;
                }
                if (isset($seen[strtolower($label)])) {
                    return '"' . $label . '" is in the ' . $meta[0] . ' list twice.';
                }
                $seen[strtolower($label)] = true;
                $row = array('label' => $label, 'active' => !empty($r['active']) ? 1 : 0, 'order' => (int) ($r['order'] ?? 0));
                if ($meta[2]) {
                    $row['total'] = !empty($r['total']) ? 1 : 0;
                    $row['zero']  = !empty($r['zero']) ? 1 : 0;
                }
                if (!empty($meta[3])) {
                    $row['narrative'] = mb_substr(sanitize_text_field(wp_unslash((string) ($r['narrative'] ?? ''))), 0, 200);
                }
                $rows[] = $row;
            }
            usort($rows, function ($a, $b) {
                return $a['order'] <=> $b['order'];
            });
            $new[$key] = array_map(function ($r) {
                unset($r['order']);
                return $r;
            }, $rows);
        }
        update_option('ccdf_sr_settings', $new, false);
        ccdf_audit('shift_report_settings', 'settings', null, array('before' => $before, 'after' => $new));
        return true;
    }

    /** One line of a list editor (also the template for "Add"). */
    private static function list_row($key, $i, $r, $has_total, $has_narr = false)
    {
        $n = 'sr_list[' . $key . '][' . $i . ']';
        ob_start();
        ?>
        <tr class="bi-col-row">
          <td class="bi-col-drag" title="Drag to change the order">&#x283F;<input type="hidden" name="<?php echo esc_attr($n); ?>[order]" value="<?php echo esc_attr($i); ?>" class="bi-col-order"><input type="hidden" name="<?php echo esc_attr($n); ?>[deleted]" value="" class="bi-col-deleted"></td>
          <td><input type="text" name="<?php echo esc_attr($n); ?>[label]" maxlength="60" value="<?php echo esc_attr((string) ($r['label'] ?? '')); ?>" aria-label="Label" class="bi-col-label"></td>
          <?php if ($has_narr): ?>
            <td><input type="text" name="<?php echo esc_attr($n); ?>[narrative]" maxlength="200" value="<?php echo esc_attr((string) ($r['narrative'] ?? '')); ?>" placeholder="e.g. Secure, no issues noted" aria-label="Default notes"></td>
          <?php endif; ?>
          <?php if ($has_total): ?>
            <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[total]" value="1"<?php checked(!empty($r['total'])); ?> aria-label="Counts toward the TOTAL"></td>
            <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[zero]" value="1"<?php checked(ccdf_sr_count_zero($r, is_numeric($i) ? (int) $i : 1)); ?> aria-label="Blank counts as 0"></td>
          <?php endif; ?>
          <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[active]" value="1"<?php checked(!isset($r['active']) || !empty($r['active'])); ?> aria-label="Show on the form"></td>
          <td class="bi-col-btns"><button type="button" class="btn-move" data-bi-move="up" title="Move up" aria-label="Move up">&#9650;</button><button type="button" class="btn-move" data-bi-move="down" title="Move down" aria-label="Move down">&#9660;</button><button type="button" class="btn-danger btn-small" data-bi-delete title="Remove">Remove</button></td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public static function render_settings()
    {
        global $wpdb;
        if (!wp_script_is('ccdf-sr-admin', 'registered')) {
            wp_register_script('ccdf-sr-admin', CCDF_SR_URL . 'assets/shift-report-admin.js', array(), CCDF_VERSION, true);
        }
        wp_enqueue_script('ccdf-sr-admin');
        $s     = ccdf_sr_settings();
        ?>
        <div class="card">
          <h3>📄 End of Shift Report</h3>
          <p class="muted">The <strong>📄 End of Shift Report</strong> tab on the Shift Log builds the End of Shift Report in stages. The date and shift card come from the user's shift (the card chosen on the Shift Log setup screen). Everything entered is shared by the users below working that shift, and it clears by itself <?php echo (int) CCDF_SR_CLEAR_MINUTES; ?> minutes after the shift ends, so print the report before then.</p>
          <form method="post" action="<?php echo esc_url(CCDF_Admin::url(array('ccdf_s' => 'shiftreport'))); ?>" class="addon-settings" id="sr-settings-form">
            <?php CCDF_Admin::hidden('shiftreport', 'save'); ?>

            <style>.ccdf .sr-user-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:2px 12px;max-height:240px;overflow-y:auto;padding:6px 8px;border:1px solid var(--border);border-radius:6px}.ccdf .sr-user-list .check{font-weight:400;margin:2px 0}</style>
            <h4>Who can use the Shift Report</h4>
            <div class="form-group">
              <span class="field-label">Ranks that can use it</span>
              <?php $ranks = ccdf_rank_options(); if (!$ranks): ?><p class="muted">No ranks found on the registration form.</p><?php endif; ?>
              <div class="sr-user-list">
                <?php foreach ($ranks as $val => $lab): ?>
                  <label class="check"><input type="checkbox" name="sr_ranks[]" value="<?php echo esc_attr($val); ?>"<?php checked(in_array((string) $val, array_map('strval', (array) $s['ranks']), true)); ?>> <?php echo esc_html($lab); ?></label>
                <?php endforeach; ?>
              </div>
              <small class="muted">Only users with a checked rank (the rank on their profile) see the 📄 End of Shift Report tab. Site administrators can always use it to set it up and test it; read-only accounts never see it.</small>
            </div>

            <h4 style="margin-top:18px;">Email Report recipients</h4>
            <div class="form-group">
              <label for="sr_emails">Send the report to (one address per line)</label>
              <textarea id="sr_emails" name="sr_emails" rows="3" placeholder="shift.commander@example.com"><?php echo esc_textarea(implode("\n", (array) $s['emails'])); ?></textarea>
              <small class="muted">✉️ Email Report on the Report Form sends the PDF to these addresses. The email comes from the person who clicks it (their account email), so replies go to them.</small>
            </div>

            <h4 style="margin-top:18px;">Form heading</h4>
            <div class="grid-2">
              <div class="form-group"><label for="sr_title">Title</label><input type="text" id="sr_title" name="sr_title" maxlength="80" value="<?php echo esc_attr($s['title']); ?>"></div>
              <div class="form-group"><label for="sr_revision">Revision (printed at the bottom)</label><input type="text" id="sr_revision" name="sr_revision" maxlength="40" value="<?php echo esc_attr($s['revision']); ?>"></div>
            </div>
            <small class="muted">The facility name at the top is the one in Settings.</small>

            <?php foreach (ccdf_sr_lists() as $key => $meta): ?>
              <div class="bi-cols-head" style="margin-top:18px;">
                <h4><?php echo esc_html($meta[0]); ?></h4>
                <button type="button" class="btn-secondary btn-small" data-sr-add="<?php echo esc_attr($key); ?>">➕ Add <?php echo esc_html(strtolower($meta[1])); ?></button>
              </div>
              <?php if ($key === 'counts'): ?>
                <p class="muted">The lines on the Beginning Count and Ending Count tabs (rename them here). Lines with "In TOTAL" checked are added up into Total Inmates. "Blank = 0" lines show a 0 placeholder and count as 0 when left blank; the others must be typed.</p>
              <?php endif; ?>
              <div class="table-wrap"><table class="addon-cols">
                <thead><tr><th style="width:36px;"></th><th<?php echo !empty($meta[3]) ? ' style="width:22%;"' : ''; ?>><?php echo esc_html($meta[1]); ?></th><?php if (!empty($meta[3])): ?><th>Default notes (shown in Notes on the form; the user can change them)</th><?php endif; ?><?php if ($meta[2]): ?><th style="width:90px;">In TOTAL</th><th style="width:100px;" title="Shows a 0 placeholder; left blank it counts as 0">Blank = 0</th><?php endif; ?><th style="width:70px;">Show</th><th style="width:190px;"></th></tr></thead>
                <tbody id="sr-body-<?php echo esc_attr($key); ?>">
                  <?php foreach ((array) $s[$key] as $i => $r) { echo self::list_row($key, $i, $r, $meta[2], !empty($meta[3])); } // escaped in list_row ?>
                </tbody>
              </table></div>
              <template id="sr-tpl-<?php echo esc_attr($key); ?>"><?php echo self::list_row($key, '__I__', array('label' => '', 'active' => 1, 'total' => 1, 'zero' => 1, 'narrative' => ''), $meta[2], !empty($meta[3])); // escaped ?></template>
            <?php endforeach; ?>

            <div class="form-group" style="margin-top:18px;max-width:340px;">
              <label for="sr_monitor_lines">Number of counts monitored (Count Monitoring lines)</label>
              <input type="number" id="sr_monitor_lines" name="sr_monitor_lines" min="1" max="6" value="<?php echo (int) $s['monitor_lines']; ?>">
              <small class="muted">Each line has a Count Time and Count Observed By (1-6).</small>
            </div>
            <p class="muted" style="margin-top:14px;">The Fence Check lines are filled in from Central Control's FENCE CHECK STARTED / COMPLETED entries logged during the shift (Officer Inside Perimeter = INNER PERIMETER, Officer Outside Perimeter = OUTER PERIMETER). </p>

            <button type="submit" style="margin-top:16px;">💾 Save Shift Report settings</button>
          </form>
        </div>
        <?php
    }
}
