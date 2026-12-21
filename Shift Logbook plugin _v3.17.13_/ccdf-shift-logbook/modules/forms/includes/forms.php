<?php
/**
 * Forms: fillable PDF forms filled in on screen.
 *
 *  - Admin Panel > 📑 Forms (site administrators and logbook Admins): add a form by uploading its fillable PDF. The
 *    browser reads the PDF's fields (pdf-lib) and sends them with the file; each field can then be renamed, typed,
 *    made required, filled in automatically (today's date, the user's name ...) or hidden. Per form: who can use it
 *    (by rank, or every full-access user), who "Email" sends it to, and whether it is in the index.
 *  - The "📑 Forms" tab on the Shift Log: the forms index for this user and the form on screen.
 *  - A filled form is drawn onto the original PDF in the browser and printed, downloaded (the user picks where) or
 *    emailed to an A/S, S/S or SCO (the ranks set in Admin Panel > 📑 Forms). Filled forms are NOT kept on the site:
 *    the only thing stored is each user's draft (what they have typed so far), until they clear it or for
 *    CCDF_FM_DRAFT_DAYS days. Blank form PDFs live in wp-content/uploads/ccdf-forms/, blocked from direct access.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Field types a form field can have on screen. */
function ccdf_fm_types()
{
    return array(
        'text'     => 'Text',
        'textarea' => 'Text, several lines',
        'select'   => 'Dropdown',
        'checkbox' => 'Check box',
        'date'     => 'Date',
        'time'     => 'Time (HHMM)',
        'number'   => 'Number',
        'fixed'    => 'Fixed text (printed, not changed)',
    );
}

/** What a field can be filled in with automatically (the user can still change it unless the field is Fixed). */
function ccdf_fm_autofills()
{
    return array(
        ''         => '—',
        'today'    => "Today's date",
        'time'     => 'Time now (HHMM)',
        'year'     => 'This year',
        'user'     => 'Name and Rank',
        'empno'    => 'User (Employee #)', // the website username is the Employee Number
        'facility' => 'Facility name',
        'post'     => "User's post",
        'card'     => "User's shift card",
    );
}

function ccdf_fm_forms()
{
    $f = get_option('ccdf_fm_forms', array());
    if (!is_array($f)) {
        return array();
    }
    // Forms saved by earlier versions: "Name of the user" is now Name and Rank; dates print as mm/dd/yyyy.
    foreach ($f as $k => $form) {
        foreach ((array) ($form['fields'] ?? array()) as $i => $fd) {
            if (($fd['auto'] ?? '') === 'username') {
                $f[$k]['fields'][$i]['auto'] = 'user';
            }
            $f[$k]['fields'][$i]['datefmt'] = CCDF_FM_DATEFMT;
        }
    }
    return $f;
}

function ccdf_fm_form($id)
{
    $all = ccdf_fm_forms();
    return $all[(int) $id] ?? null;
}

/** A box someone writes in: several lines, or a text field tall enough for them. */
function ccdf_fm_is_writing_box($fd)
{
    $t = (string) ($fd['type'] ?? '');
    return $t === 'textarea' || ($t === 'text' && (float) ($fd['rect'][3] ?? 0) >= 30);
}

/** The box of a form that runs on to a continuation page: its field id (the one chosen, else the largest box). */
function ccdf_fm_cont_box($form, $chosen = '')
{
    $best = '';
    $area = -1;
    foreach ((array) ($form['fields'] ?? array()) as $fd) {
        if (!ccdf_fm_is_writing_box($fd)) {
            continue;
        }
        if ($chosen !== '' && $fd['id'] === $chosen) {
            return $fd['id'];
        }
        $a = (float) ($fd['rect'][2] ?? 0) * (float) ($fd['rect'][3] ?? 0);
        if ($a > $area) {
            $area = $a;
            $best = $fd['id'];
        }
    }
    return $best;
}

/**
 * A form's continuation page (e.g. "5-1C Page 2"), or null: array(id, form, from (box on the form), to (box on the
 * continuation page, the one with the same PDF name, else its largest box)).
 */
function ccdf_fm_cont($form)
{
    $cid = (int) ($form['cont_form'] ?? 0);
    $cf  = $cid ? ccdf_fm_form($cid) : null;
    if (!$cf || (int) ($form['id'] ?? 0) === $cid) {
        return null;
    }
    $from = ccdf_fm_cont_box($form, (string) ($form['cont_field'] ?? ''));
    if ($from === '') {
        return null;
    }
    $name = '';
    foreach ($form['fields'] as $fd) {
        if ($fd['id'] === $from) {
            $name = (string) $fd['name'];
        }
    }
    $to = '';
    $pick = (string) ($form['cont_to'] ?? '');   // chosen on the form's page
    foreach ($cf['fields'] as $fd) {
        if ($pick !== '' && $fd['id'] === $pick && ccdf_fm_is_writing_box($fd)) {
            $to = $fd['id'];
            break;
        }
    }
    foreach ($cf['fields'] as $fd) {
        if ($to !== '') {
            break;
        }
        if (ccdf_fm_is_writing_box($fd) && (string) $fd['name'] === $name) {
            $to = $fd['id'];
        }
    }
    $to = $to !== '' ? $to : ccdf_fm_cont_box($cf);
    return $to !== '' ? array('id' => $cid, 'form' => $cf, 'from' => $from, 'to' => $to,
        'chars_from' => max(0, (int) ($form['cont_chars'] ?? 0)), 'chars_to' => max(0, (int) ($form['cont_chars2'] ?? 0))) : null;
}

/** Is this form the continuation page of a form the user can use? */
function ccdf_fm_is_cont_of_usable($id)
{
    foreach (ccdf_fm_forms() as $fid => $f) {
        if ((int) ($f['cont_form'] ?? 0) === (int) $id && (int) $fid !== (int) $id && ccdf_fm_can_use($f)) {
            return true;
        }
    }
    return false;
}

function ccdf_fm_save_forms($forms)
{
    update_option('ccdf_fm_forms', $forms, false);
}

/**
 * Sections of the forms index (e.g. Shift, Supervisor, Central Control), in order: list of array(id, name, active).
 * Edited in Admin Panel > 📑 Forms; each form is placed in one or more of them.
 */
function ccdf_fm_sections($active_only = false)
{
    $s = get_option('ccdf_fm_sections', null);
    if (!is_array($s)) {
        $s = array(
            array('id' => 1, 'name' => 'Shift', 'active' => 1),
            array('id' => 2, 'name' => 'Supervisor', 'active' => 1),
            array('id' => 3, 'name' => 'Central Control', 'active' => 1),
        );
    }
    $s = array_values(array_filter($s, function ($x) { return is_array($x) && !empty($x['id']) && (string) ($x['name'] ?? '') !== ''; }));
    // Subsections (e.g. Supervisor › Transport): parent = a top-level section; one level only.
    $top = array();
    foreach ($s as $x) {
        if (empty($x['parent'])) {
            $top[(int) $x['id']] = true;
        }
    }
    foreach ($s as &$x) {
        $p = (int) ($x['parent'] ?? 0);
        $x['parent'] = ($p && $p !== (int) $x['id'] && isset($top[$p])) ? $p : 0;
    }
    unset($x);
    if ($active_only) {   // a hidden section hides its subsections too
        $on = array();
        foreach ($s as $x) {
            $on[(int) $x['id']] = !empty($x['active']);
        }
        return array_values(array_filter($s, function ($x) use ($on) { return !empty($x['active']) && (!$x['parent'] || !empty($on[$x['parent']])); }));
    }
    return $s;
}

/** "Supervisor › Transport" for a subsection, the name for a section. */
function ccdf_fm_section_label($sx, $all = null)
{
    $all = $all ?? ccdf_fm_sections();
    if (!empty($sx['parent'])) {
        foreach ($all as $p) {
            if ((int) $p['id'] === (int) $sx['parent']) {
                return $p['name'] . ' › ' . $sx['name'];
            }
        }
    }
    return (string) $sx['name'];
}

/** May this user use "All sections" in the Forms tab? Set in Admin Panel > Forms (off by default). */
function ccdf_fm_can_all()
{
    $c   = CCDF_Auth::ctx();
    $set = ccdf_fm_settings();
    if (!empty($set['all_everyone'])) {
        return true;
    }
    $rank = strtolower(trim(ccdf_user_rank($c['wp_user']->ID)));
    if ($rank === '' || !empty($c['is_external']) || ($c['status'] ?? '') !== 'ok') {
        return false;
    }
    $opts = ccdf_rank_options();
    foreach ((array) $set['all_ranks'] as $r) {
        if (strtolower((string) $r) === $rank || strtolower((string) ($opts[$r] ?? '')) === $rank) {
            return true;
        }
    }
    return false;
}

/**
 * 3.15.0 kept filled copies on the site; from 3.16.0 nothing filled is stored. Removes that table and its files once.
 */
function ccdf_fm_install()
{
    global $wpdb;
    if (get_option('ccdf_fm_db_version', false) === false) {
        return;
    }
    $t = preg_replace('/[^A-Za-z0-9_]/', '', CCDF_TABLE_PREFIX) . 'form_submissions';
    $n = (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . $t . '`'); // phpcs:ignore WordPress.DB
    $wpdb->query('DROP TABLE IF EXISTS `' . $t . '`'); // phpcs:ignore WordPress.DB
    $dir = ccdf_fm_dir();
    $removed = 0;
    if ($dir !== '' && is_dir($dir . '/filled')) {
        foreach ((array) glob($dir . '/filled/*') as $f) {
            if (is_file($f) && @unlink($f)) {
                $removed++;
            }
        }
        @rmdir($dir . '/filled');
    }
    delete_option('ccdf_fm_db_version');
    if (function_exists('ccdf_audit')) {
        ccdf_audit('forms_filled_copies_removed', 'form', null, array('rows' => $n, 'files' => $removed, 'why' => 'Filled forms are no longer kept on the site'));
    }
}

/** Forms settings (all forms): which ranks can be chosen as email recipients. */
function ccdf_fm_settings()
{
    $s = get_option('ccdf_fm_settings', null);
    if (!is_array($s)) {
        // First time: the ranks called A/S, S/S or SCO in the rank_field profile field.
        $ranks = array();
        foreach (ccdf_rank_options() as $k => $l) {
            $norm = function ($v) { return strtoupper(preg_replace('/[^A-Za-z\/]/', '', (string) $v)); };
            if (in_array($norm($k), array('A/S', 'S/S', 'SCO'), true) || in_array($norm($l), array('A/S', 'S/S', 'SCO'), true)) {
                $ranks[] = (string) $k;
            }
        }
        $s = array('email_ranks' => $ranks);
    }
    return wp_parse_args($s, array('email_ranks' => array(), 'all_everyone' => 0, 'all_ranks' => array()));
}

/**
 * Who a filled form can be emailed to: active facility accounts (full access) whose rank is one of the email ranks,
 * with an email address. Returns wp_user_id => array(name, email), sorted by last name.
 */
function ccdf_fm_recipients()
{
    global $wpdb;
    $ranks = array_map('strtolower', array_map('strval', (array) ccdf_fm_settings()['email_ranks']));
    if (!$ranks) {
        return array();
    }
    $opts = ccdf_rank_options();
    $want = array();
    foreach ($ranks as $r) {
        $want[$r] = true;
        foreach ($opts as $k => $l) {
            if (strtolower((string) $k) === $r) {
                $want[strtolower((string) $l)] = true;
            }
        }
    }
    $rows = (array) $wpdb->get_results('SELECT email, last_name, first_initial, display_name FROM `' . CCDF_DB::t('users') . '` WHERE is_active = 1');
    $out  = array();
    foreach ($rows as $r) {
        $email = strtolower(trim((string) $r->email));
        if (!is_email($email) || !str_ends_with($email, CCDF_Settings::domain())) {
            continue;
        }
        $wpu = get_user_by('email', $email);
        if (!$wpu || ccdf_is_read_only($wpu)) {
            continue;
        }
        $rank = strtolower(trim(ccdf_user_rank($wpu->ID)));
        if ($rank === '' || empty($want[$rank])) {
            continue;
        }
        $out[(int) $wpu->ID] = array('name' => ccdf_formal_name($wpu, $r->display_name), 'email' => $email, 'sort' => strtolower($r->last_name . ' ' . $r->first_initial));
    }
    uasort($out, function ($a, $b) { return strnatcmp($a['sort'], $b['sort']); });
    return $out;
}

/** The protected folder for form templates and filled copies. Returns the path or ''. */
function ccdf_fm_dir($sub = '')
{
    $up = wp_upload_dir(null, false);
    if (!empty($up['error']) && empty($up['basedir'])) {
        return '';
    }
    $dir = trailingslashit($up['basedir']) . 'ccdf-forms';
    if (!is_dir($dir) && !wp_mkdir_p($dir)) {
        return '';
    }
    if (!file_exists($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "# CCDF Shift Logbook forms: served only through the logbook.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        @file_put_contents($dir . '/web.config', "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
        @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
    }
    if ($sub !== '') {
        $dir .= '/' . $sub;
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return '';
        }
        if (!file_exists($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
    }
    return $dir;
}

/** A file inside the forms folder ('' if the name is not safe or the file is missing). */
function ccdf_fm_path($rel)
{
    $rel  = ltrim(str_replace(array('..', '\\'), '', (string) $rel), '/');
    $base = ccdf_fm_dir();
    if ($rel === '' || $base === '' || !preg_match('#^templates/[A-Za-z0-9._-]+\.pdf$#', $rel)) {
        return '';
    }
    $p = $base . '/' . $rel;
    return is_readable($p) ? $p : '';
}

/** Can the signed-in user fill in this form? */
function ccdf_fm_can_use($form)
{
    if (!$form || !is_user_logged_in()) {
        return false;
    }
    $c = CCDF_Auth::ctx();
    if ($c['status'] !== 'ok') {
        return false;
    }
    if (!empty($c['is_admin']) || !empty($c['is_lb_admin'])) {
        return true;                       // site administrators and logbook Admins: every form (also hidden ones)
    }
    if (empty($form['active']) || !empty($c['is_external'])) {
        return false;
    }
    $acc = (array) ($form['access'] ?? array());
    if (!empty($acc['all'])) {
        return true;
    }
    $rank = strtolower(trim(ccdf_user_rank($c['wp_user']->ID)));
    if ($rank === '') {
        return false;
    }
    $opts = ccdf_rank_options();
    foreach ((array) ($acc['ranks'] ?? array()) as $r) {
        if (strtolower((string) $r) === $rank || strtolower((string) ($opts[$r] ?? '')) === $rank) {
            return true;
        }
    }
    return false;
}

/** Forms this user can fill in (id => form), in index order. */
function ccdf_fm_usable()
{
    $out   = array();
    $all   = ccdf_fm_forms();
    $sheet = array();   // continuation pages (e.g. "5-1C Page 2") are opened from their form, not listed
    foreach ($all as $id => $f) {
        $c = (int) ($f['cont_form'] ?? 0);
        if ($c && $c !== (int) $id) {
            $sheet[$c] = true;
        }
    }
    foreach ($all as $id => $f) {
        if (!isset($sheet[(int) $id]) && ccdf_fm_can_use($f)) {
            $out[$id] = $f;
        }
    }
    uasort($out, function ($a, $b) {                  // alphabetical by title (then form number)
        return strnatcasecmp($a['title'] . ' ' . $a['code'], $b['title'] . ' ' . $b['code']);
    });
    return $out;
}

/** Show the 📑 Forms tab? */
function ccdf_fm_has_tab()
{
    return is_user_logged_in() && (bool) ccdf_fm_usable();
}

/** Clean, recheck and complete the field list the admin page sends (from the browser's reading of the PDF). */
function ccdf_fm_clean_fields($list, $pages, $old = array())
{
    $types = ccdf_fm_types();
    $autos = ccdf_fm_autofills();
    $out   = array();
    $seen  = array();
    foreach ((array) $list as $f) {
        if (!is_array($f)) {
            continue;
        }
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($f['id'] ?? ''));
        if ($id === '' || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $page = max(0, (int) ($f['page'] ?? 0));
        if (!isset($pages[$page])) {
            continue;
        }
        $rect = array_map('floatval', array_slice(array_values((array) ($f['rect'] ?? array())), 0, 4));
        if (count($rect) !== 4 || $rect[2] <= 0 || $rect[3] <= 0) {
            continue;
        }
        $type = isset($types[$f['type'] ?? '']) ? $f['type'] : 'text';
        $opts = array();
        foreach ((array) ($f['options'] ?? array()) as $o) {
            $o = mb_substr(sanitize_text_field((string) $o), 0, 120);
            if ($o !== '') {
                $opts[] = $o;
            }
        }
        $opts = array_slice(array_values(array_unique($opts)), 0, 60);
        if ($type === 'select' && !$opts) {
            $type = 'text';
        }
        $out[] = array(
            'id'       => $id,
            'name'     => mb_substr(sanitize_text_field((string) ($f['name'] ?? $id)), 0, 190),
            'label'    => mb_substr(sanitize_text_field((string) ($f['label'] ?? $id)), 0, 150) ?: $id,
            'type'     => $type,
            'options'  => $opts,
            'page'     => $page,
            'rect'     => array_map(function ($v) { return round($v, 2); }, $rect),
            'maxlen'   => max(0, min(5000, (int) ($f['maxlen'] ?? 0))),
            'value'    => mb_substr(sanitize_textarea_field((string) ($f['value'] ?? '')), 0, 2000),
            'datefmt'  => CCDF_FM_DATEFMT,   // every date prints as mm/dd/yyyy
            'align'    => in_array(($f['align'] ?? ''), array('l', 'c', 'r'), true) ? $f['align'] : 'l',
            'size'     => max(0, min(24, (float) ($f['size'] ?? 0))),
            'auto'     => ($f['auto'] ?? '') === 'username' ? 'user' : (isset($autos[$f['auto'] ?? '']) ? (string) $f['auto'] : ''),
            'required' => !empty($f['required']) ? 1 : 0,
            'show'     => array_key_exists('show', $f) ? (!empty($f['show']) ? 1 : 0) : 1,
            'help'     => mb_substr(sanitize_text_field((string) ($f['help'] ?? '')), 0, 200),
            'rules'    => array_slice(array_values(array_map(function ($v) { return round((float) $v, 2); }, array_filter((array) ($f['rules'] ?? array()), 'is_numeric'))), 0, 200),
        );
    }
    return $out;
}

/** The text that goes on the form for a filled field, from what the browser sent (server-side check). */
function ccdf_fm_clean_value($f, $v)
{
    if ($f['type'] === 'checkbox') {
        return !empty($v) ? '1' : '';
    }
    $v = (string) (is_scalar($v) ? $v : '');
    if (ccdf_fm_is_writing_box($f)) {
        $v = sanitize_textarea_field($v);
    } else {
        $v = sanitize_text_field($v);
    }
    // Several-lines boxes can go on to a continuation page, so the PDF's own limit does not apply to them.
    $max = ccdf_fm_is_writing_box($f) ? 20000 : ($f['maxlen'] > 0 ? $f['maxlen'] : 500);
    $v   = mb_substr($v, 0, $max);
    if ($f['type'] === 'select' && $v !== '' && !in_array($v, $f['options'], true)) {
        return '';
    }
    if ($f['type'] === 'date' && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return '';
    }
    if ($f['type'] === 'time' && $v !== '' && !preg_match('/^([01]\d|2[0-3])[0-5]\d$/', $v)) {
        return '';
    }
    if ($f['type'] === 'number' && $v !== '' && !is_numeric($v)) {
        return '';
    }
    return $v;
}

/** How long an unfinished form (draft) is kept for its user, in days. */
define('CCDF_FM_DRAFT_DAYS', 7);
define('CCDF_FM_DATEFMT', 'mm/dd/yyyy');   // how every date prints on a form

/** The user's draft of a form (array values, at, sid) or null. Older than CCDF_FM_DRAFT_DAYS: removed. */
function ccdf_fm_draft($form_id, $uid = 0)
{
    $uid = $uid ? (int) $uid : get_current_user_id();
    $d   = get_user_meta($uid, 'ccdf_fm_draft_' . (int) $form_id, true);
    if (!is_array($d) || empty($d['at'])) {
        return null;
    }
    if ((int) $d['at'] < time() - CCDF_FM_DRAFT_DAYS * DAY_IN_SECONDS) {
        delete_user_meta($uid, 'ccdf_fm_draft_' . (int) $form_id);
        return null;
    }
    return $d;
}

/** Daily: removes drafts nobody touched for CCDF_FM_DRAFT_DAYS days. */
function ccdf_fm_sweep()
{
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare("SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like('ccdf_fm_draft_') . '%'));
    $old  = time() - CCDF_FM_DRAFT_DAYS * DAY_IN_SECONDS;
    foreach ((array) $rows as $r) {
        $d = maybe_unserialize($r->meta_value);
        if (!is_array($d) || (int) ($d['at'] ?? 0) < $old) {
            $wpdb->delete($wpdb->usermeta, array('umeta_id' => (int) $r->umeta_id));
        }
    }
    if (function_exists('wp_cache_flush_group')) {
        wp_cache_flush_group('user_meta');
    }
}

class CCDF_FM
{
    const NS        = 'ccdf/v1';
    const MAX_BYTES = 10485760;            // 10 MB per form PDF

    public static function init()
    {
        ccdf_fm_install();
        add_filter('ccdf_standalone_styles', function ($h) {
            $h[] = 'ccdf-fm';
            return $h;
        });
        add_filter('ccdf_standalone_scripts', function ($h) {
            $h[] = 'ccdf-fm';
            $h[] = 'ccdf-fm-pdf';
            $h[] = 'ccdf-fm-admin';
            return $h;
        });
        add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('ccdf_app_tabs', array(__CLASS__, 'tab_button'));
        add_filter('ccdf_app_tab_labels', function ($t) {
            $out = array();
            foreach ($t as $k => $v) {
                if ($k === 'overview') {
                    $out['forms'] = '📑 Forms';
                }
                $out[$k] = $v;
            }
            return $out + array('forms' => '📑 Forms');
        });
        add_action('ccdf_app_tab_panels', array(__CLASS__, 'tab_panel'));
        add_action('ccdf_app_enqueue', array(__CLASS__, 'enqueue_app'));
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_filter('ccdf_admin_sections', array(__CLASS__, 'admin_section'));
        add_action('admin_menu', array(__CLASS__, 'menu'), 25);
        add_action('wp_ajax_ccdf_fm_file', array(__CLASS__, 'serve'));
        add_action('ccdf_fm_sweep', 'ccdf_fm_sweep');
        if (!wp_next_scheduled('ccdf_fm_sweep')) {
            wp_schedule_event(time() + 600, 'daily', 'ccdf_fm_sweep');
        }
    }

    public static function pdf_js_url()
    {
        return CCDF_FM_URL . 'assets/vendor/pdfjs/pdf.min.js?ver=3.11.174';
    }

    public static function pdf_worker_url()
    {
        return CCDF_FM_URL . 'assets/vendor/pdfjs/pdf.worker.min.js?ver=3.11.174';
    }

    public static function pdf_lib_url()
    {
        return CCDF_URL . 'modules/booking-intake/assets/vendor/pdf-lib.min.js?ver=1.17.1';
    }

    public static function register_assets()
    {
        wp_register_style('ccdf-fm', CCDF_FM_URL . 'assets/forms.css', array('ccdf'), CCDF_VERSION);
        wp_register_script('ccdf-fm-pdf', CCDF_FM_URL . 'assets/forms-pdf.js', array(), CCDF_VERSION, true);
        wp_register_script('ccdf-fm', CCDF_FM_URL . 'assets/forms.js', array('ccdf-app', 'ccdf-fm-pdf'), CCDF_VERSION, true);
        wp_register_script('ccdf-fm-admin', CCDF_FM_URL . 'assets/forms-admin.js', array('ccdf-fm-pdf'), CCDF_VERSION, true);
    }

    // ------------------------------------------------------------------ Shift Log tab
    public static function tab_button()
    {
        if (ccdf_fm_has_tab()) {
            echo '<button type="button" id="btn-tab-forms" class="tab-btn" data-tab="forms">📑 Forms</button>';
        }
    }

    public static function tab_panel()
    {
        if (ccdf_fm_has_tab()) {
            echo '<div id="tab-forms" class="card tab-content hidden"><div id="fm-root"><p class="muted">Loading the forms&hellip;</p></div></div>';
        }
    }

    public static function enqueue_app()
    {
        if (!ccdf_fm_has_tab()) {
            return;
        }
        if (!wp_script_is('ccdf-fm', 'registered')) {
            self::register_assets();
        }
        wp_enqueue_style('ccdf-fm');
        wp_enqueue_script('ccdf-fm');
        wp_add_inline_script('ccdf-fm', 'window.CCDF_FM = ' . wp_json_encode(array(
            'pdfLib' => self::pdf_lib_url(),
            'pdfJs'  => self::pdf_js_url(),                 // draws the form, the preview and the printout
            'pdfWorker' => self::pdf_worker_url(),
            'file'   => admin_url('admin-ajax.php?action=ccdf_fm_file'),
        )) . ';', 'before');
    }

    // ------------------------------------------------------------------ REST
    public static function routes()
    {
        $p = array(__CLASS__, 'perm');
        register_rest_route(self::NS, '/forms', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_index'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/forms/(?P<id>\d+)', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_form'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/forms/(?P<id>\d+)/draft', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_draft'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/forms/(?P<id>\d+)/draft/clear', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_draft_clear'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/forms/(?P<id>\d+)/email', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_email'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/forms/(?P<id>\d+)/done', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_done'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/forms/recipients', array('methods' => 'GET', 'callback' => array(__CLASS__, 'rest_recipients'), 'permission_callback' => $p));
        register_rest_route(self::NS, '/forms/prefs', array('methods' => 'POST', 'callback' => array(__CLASS__, 'rest_prefs'), 'permission_callback' => $p));
    }

    public static function perm()
    {
        if (!is_user_logged_in()) {
            return new WP_Error('ccdf_session', 'Session expired. Please log in again.', array('status' => 401));
        }
        return ccdf_fm_has_tab() ? true : new WP_Error('ccdf_forbidden', 'You do not have access to any forms.', array('status' => 403));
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

    private static function brief($id, $f)
    {
        return array(
            'id'     => (int) $id,
            'code'   => (string) $f['code'],
            'title'  => (string) $f['title'],
            'desc'   => (string) ($f['desc'] ?? ''),
            'fields' => count(array_filter((array) $f['fields'], function ($x) { return !empty($x['show']) && $x['type'] !== 'fixed'; })),
            'active' => !empty($f['active']),
            'sections' => array_values(array_map('intval', (array) ($f['sections'] ?? array()))),
        );
    }

    public static function rest_index()
    {
        $forms = array();
        foreach (ccdf_fm_usable() as $id => $f) {
            $forms[] = self::brief($id, $f);
        }
        $secs = array_map(function ($x) { return array('id' => (int) $x['id'], 'name' => (string) $x['name'], 'parent' => (int) $x['parent']); }, ccdf_fm_sections(true));
        return self::out(array('success' => true, 'forms' => $forms, 'sections' => $secs, 'all' => ccdf_fm_can_all(),
            'default' => (string) get_user_meta(get_current_user_id(), 'ccdf_fm_default_section', true)));
    }

    /** The user's default section in the Forms tab (kept on their account, so it follows them to any PC). */
    public static function rest_prefs(WP_REST_Request $req)
    {
        $in  = (array) $req->get_json_params();
        $def = (string) ($in['default'] ?? '');
        $ok  = $def === '' || $def === 'all' || $def === '0' || in_array((int) $def, array_map(function ($x) { return (int) $x['id']; }, ccdf_fm_sections(true)), true);
        if (!$ok || ($def === 'all' && !ccdf_fm_can_all())) {
            return self::fail('That section is not available.', 400);
        }
        update_user_meta(get_current_user_id(), 'ccdf_fm_default_section', $def);
        return self::out(array('success' => true, 'default' => $def));
    }

    /** What filling in a form needs: its fields and the values filled in automatically for this user. */
    public static function rest_form(WP_REST_Request $req)
    {
        $id = (int) $req['id'];
        $f  = ccdf_fm_form($id);
        if (!ccdf_fm_can_use($f)) {
            return self::fail('That form is not available to you.', 404);
        }
        $c    = CCDF_Auth::ctx();
        $card = ccdf_shift_card_for_user();
        $now  = current_time('timestamp');
        return self::out(array(
            'success' => true,
            'form'    => array_merge(self::brief($id, $f), array('fields' => array_values((array) $f['fields']), 'pages' => $f['pages'])),
            'template' => add_query_arg(array('form' => $id, 'v' => substr((string) $f['sha'], 0, 10)), admin_url('admin-ajax.php?action=ccdf_fm_file')),
            'auto'    => self::auto_values(),
            'now'   => $now,
            'cont'  => ($k = ccdf_fm_cont($f)) ? array(
                'form'     => array_merge(self::brief($k['id'], $k['form']), array('fields' => array_values((array) $k['form']['fields']), 'pages' => $k['form']['pages'])),
                'template' => add_query_arg(array('form' => $k['id'], 'v' => substr((string) $k['form']['sha'], 0, 10)), admin_url('admin-ajax.php?action=ccdf_fm_file')),
                'from'     => $k['from'],
                'to'       => $k['to'],
                'chars_from' => $k['chars_from'],
                'chars_to'   => $k['chars_to'],
            ) : null,
            'draft' => ($d = ccdf_fm_draft($id)) ? array('values' => (object) $d['values'], 'cont' => array_values((array) ($d['cont'] ?? array())), 'pages' => array_map(function ($p) { return (object) $p; }, array_values((array) ($d['pages'] ?? array()))), 'at' => wp_date('m/d/Y H:i', (int) $d['at']), 'sid' => (int) ($d['sid'] ?? 0),
                'expires' => wp_date('m/d/Y', (int) $d['at'] + CCDF_FM_DRAFT_DAYS * DAY_IN_SECONDS)) : null,
            'draft_days' => CCDF_FM_DRAFT_DAYS,
        ));
    }

    /** The values "Fill in automatically" puts in, for the signed-in user. */
    public static function auto_values()
    {
        $c    = CCDF_Auth::ctx();
        $card = ccdf_shift_card_for_user();
        return array(
            'today'    => wp_date('Y-m-d'),
            'time'     => wp_date('Hi'),
            'year'     => wp_date('Y'),
            'user'     => ccdf_formal_name($c['wp_user'], $c['display_name']),
            'empno'    => (string) $c['wp_user']->user_login,          // the website username is the Employee Number
            'facility' => (string) CCDF_Settings::opt('facility_name'),
            'post'     => ccdf_active_post(),
            'card'     => $card ? (string) $card->name : '',
        );
    }

    /** Keeps what the user has typed so far (on the site, for this user only), until cleared or CCDF_FM_DRAFT_DAYS days. */
    public static function rest_draft(WP_REST_Request $req)
    {
        $id = (int) $req['id'];
        $f  = ccdf_fm_form($id);
        if (!ccdf_fm_can_use($f)) {
            return self::fail('That form is not available to you.', 404);
        }
        $in   = (array) $req->get_json_params();
        $vals = (array) ($in['values'] ?? array());
        $keep = array();
        foreach ((array) $f['fields'] as $fd) {
            if (!empty($fd['show']) && $fd['type'] !== 'fixed' && array_key_exists($fd['id'], $vals)) {
                $keep[$fd['id']] = ccdf_fm_clean_value($fd, $vals[$fd['id']]);
            }
        }
        // Boxes that continue on a continuation page (➕ Add page).
        $areas = array();
        foreach ((array) $f['fields'] as $fd) {
            if (ccdf_fm_is_writing_box($fd)) {
                $areas[] = $fd['id'];
            }
        }
        $cont = array_values(array_intersect(array_map('strval', (array) ($in['cont'] ?? array())), $areas));
        // Continuation pages (e.g. "5-1C Page 2"): the fields of the continuation form, one set per page.
        $pages = array();
        $k     = ccdf_fm_cont($f);
        if ($k) {
            foreach (array_slice((array) ($in['pages'] ?? array()), 0, 20) as $pv) {
                $pv  = (array) $pv;
                $one = array();
                foreach ((array) $k['form']['fields'] as $fd) {
                    if ($fd['type'] !== 'fixed' && array_key_exists($fd['id'], $pv)) {
                        $one[$fd['id']] = ccdf_fm_clean_value($fd, $pv[$fd['id']]);
                    }
                }
                $pages[] = $one;
            }
        }
        $d = array('values' => $keep, 'cont' => $cont, 'pages' => $pages, 'at' => time(), 'sid' => max(0, (int) ($in['sid'] ?? 0)));
        update_user_meta(get_current_user_id(), 'ccdf_fm_draft_' . $id, $d);
        return self::out(array('success' => true, 'at' => wp_date('m/d/Y H:i', $d['at']), 'expires' => wp_date('m/d/Y', $d['at'] + CCDF_FM_DRAFT_DAYS * DAY_IN_SECONDS)));
    }

    public static function rest_draft_clear(WP_REST_Request $req)
    {
        $id = (int) $req['id'];
        delete_user_meta(get_current_user_id(), 'ccdf_fm_draft_' . $id);
        return self::out(array('success' => true));
    }

    /** Required fields left empty (labels), checked again on the server before an email. */
    private static function missing($f, $vals)
    {
        $miss = array();
        foreach ((array) $f['fields'] as $fd) {
            if (!empty($fd['show']) && $fd['type'] !== 'fixed' && !empty($fd['required']) && ccdf_fm_clean_value($fd, $vals[$fd['id']] ?? '') === '') {
                $miss[] = $fd['label'];
            }
        }
        return $miss;
    }

    /** A/S, S/S and SCO accounts a form can be emailed to. */
    public static function rest_recipients()
    {
        $list = array();
        foreach (ccdf_fm_recipients() as $id => $r) {
            $list[] = array('id' => $id, 'name' => $r['name']);
        }
        return self::out(array('success' => true, 'recipients' => $list));
    }

    /** Emails the filled form (made in the browser) to one A/S, S/S or SCO. Nothing is kept. */
    public static function rest_email(WP_REST_Request $req)
    {
        $id = (int) $req['id'];
        $f  = ccdf_fm_form($id);
        if (!ccdf_fm_can_use($f)) {
            return self::fail('That form is not available to you.', 404);
        }
        $in   = (array) $req->get_json_params();
        $miss = self::missing($f, (array) ($in['values'] ?? array()));
        if ($miss) {
            return self::fail('Fill in the required fields: ' . implode(', ', array_slice($miss, 0, 8)) . '.');
        }
        $recips = ccdf_fm_recipients();
        $rid    = (int) ($in['to'] ?? 0);
        if (!isset($recips[$rid])) {
            return self::fail('Choose who to email it to (an A/S, S/S or SCO).');
        }
        $c    = CCDF_Auth::ctx();
        $user = $c['wp_user'];
        $lock = 'ccdf_fm_mail_' . (int) $user->ID;
        if (get_transient($lock)) {
            return self::fail('A form was just emailed. Wait a minute before sending again.', 429);
        }
        $pdf = base64_decode((string) ($in['pdf'] ?? ''), true);
        if ($pdf === false || strlen($pdf) < 200 || strlen($pdf) > 15 * MB_IN_BYTES || strncmp($pdf, '%PDF', 4) !== 0) {
            return self::fail('The form PDF could not be made. Reload the page and try again.');
        }
        $from = (string) $user->user_email;
        if (!is_email($from)) {
            return self::fail('Your account has no email address to send from.');
        }
        $name  = ccdf_formal_name($user, $c['display_name']);
        $label = trim($f['code'] . ' ' . $f['title']);
        $dir   = trailingslashit(get_temp_dir()) . 'ccdf-fm-' . wp_generate_password(12, false);
        $file  = $dir . '/' . preg_replace('#[\\\\/:*?"<>|]#', '', $label) . ' (' . wp_date('m-d-Y') . ').pdf';
        if (!wp_mkdir_p($dir) || file_put_contents($file, $pdf) === false) {
            return self::fail('The form could not be attached (temporary folder not writable).', 500);
        }
        $note = mb_substr(sanitize_textarea_field((string) ($in['message'] ?? '')), 0, 2000);
        $body = $label . "\n" . CCDF_Settings::opt('facility_name') . "\n\nSent by " . $name . ' (' . $from . ').'
            . ($note !== '' ? "\n\n" . $note : '') . "\n\nThe form is attached as a PDF.";
        $clean   = function ($v) { return trim(str_replace(array("\r", "\n", '"', '<', '>'), ' ', (string) $v)); };
        $headers = array('From: "' . $clean($name) . '" <' . $from . '>', 'Reply-To: "' . $clean($name) . '" <' . $from . '>');
        $err     = '';
        $catch   = function ($e) use (&$err) { $err = $e->get_error_message(); };
        add_action('wp_mail_failed', $catch);
        $ok = wp_mail($recips[$rid]['email'], $label, $body, $headers, array($file));
        remove_action('wp_mail_failed', $catch);
        @unlink($file);                     // nothing is kept
        @rmdir($dir);
        ccdf_audit('form_emailed', 'form', $id, array('form' => $label, 'to' => $recips[$rid]['name'], 'sent' => (bool) $ok));
        if (!$ok) {
            return self::fail('The email could not be sent' . ($err !== '' ? ': ' . $err : '.') . ' Download the form and send it yourself.', 500);
        }
        set_transient($lock, 1, MINUTE_IN_SECONDS);
        return self::out(array('success' => true, 'to' => $recips[$rid]['name']));
    }

    /** Printed or downloaded: noted in the Audit Log (which form, who, when; not the answers). */
    public static function rest_done(WP_REST_Request $req)
    {
        $id = (int) $req['id'];
        $f  = ccdf_fm_form($id);
        if (!ccdf_fm_can_use($f)) {
            return self::fail('That form is not available to you.', 404);
        }
        $what = (string) (((array) $req->get_json_params())['what'] ?? '');
        if (in_array($what, array('print', 'download'), true)) {
            ccdf_audit($what === 'print' ? 'form_printed' : 'form_downloaded', 'form', $id, array('form' => trim($f['code'] . ' ' . $f['title'])));
        }
        return self::out(array('success' => true));
    }

    /** Sends a form's blank PDF (?form=) to the browser, to people allowed to use the form. */
    public static function serve()
    {
        global $wpdb;
        if (!is_user_logged_in()) {
            wp_die(esc_html__('Please log in.', 'ccdf-logbook'), '', array('response' => 401));
        }
        $path = '';
        $name = 'form.pdf';
        if (isset($_GET['form'])) {
            $id = (int) $_GET['form'];
            $f  = ccdf_fm_form($id);
            if (!ccdf_fm_can_use($f) && !CCDF_FM::can_manage() && !($f && ccdf_fm_is_cont_of_usable($id))) {
                wp_die(esc_html__('That form is not available to you.', 'ccdf-logbook'), '', array('response' => 403));
            }
            $path = ccdf_fm_path((string) $f['file']);
            $name = trim($f['code'] . ' ' . $f['title']) . ' (blank).pdf';
        }
        if ($path === '') {
            wp_die(esc_html__('That file was not found.', 'ccdf-logbook'), '', array('response' => 404));
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        $safe = str_replace(array('"', "\r", "\n"), '', preg_replace('/[\\\\\/:*?<>|]/', '', $name));
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (!empty($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . $safe . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    // ------------------------------------------------------------------ Admin Panel > 📑 Forms
    public static function can_manage()
    {
        $c = CCDF_Auth::ctx();
        return !empty($c['is_admin']) || (!empty($c['is_lb_admin']) && $c['status'] === 'ok');
    }

    public static function menu()
    {
        add_submenu_page('ccdf-logbook', 'Forms', 'Forms', 'manage_options', 'admin.php?page=ccdf-logbook&ccdf_s=forms');
    }

    public static function admin_section($sections)
    {
        $sections['forms'] = array(
            'label'    => '📑 Forms',
            'render'   => array(__CLASS__, 'render_settings'),
            'save'     => array(__CLASS__, 'save_settings'),
            'lb_admin' => true,
        );
        return $sections;
    }

    private static function go_edit($id, $msg = '')
    {
        if ($msg !== '') {
            set_transient('ccdf_archive_msg_' . get_current_user_id(), $msg, 120);
        }
        wp_safe_redirect(CCDF_Admin::url(array('ccdf_s' => 'forms', 'fm_edit' => $id ?: null, 'ccdf_m' => $msg !== '' ? 'archived' : null)));
        exit;
    }

    /** Admin Panel POSTs. Returns true, or an error message. */
    public static function save_settings()
    {
        if (!self::can_manage()) {
            return 'Only site administrators and logbook Admins can change forms.';
        }
        $action = sanitize_key((string) ($_POST['ccdf_action'] ?? ''));
        $forms  = ccdf_fm_forms();
        $id     = (int) ($_POST['fm_id'] ?? 0);

        if ($action === 'add' || $action === 'replace') {
            $f = $_FILES['fm_pdf'] ?? null;
            if (!$f || (int) ($f['error'] ?? 4) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                return 'Choose the form\'s PDF file (fillable PDF, up to ' . size_format(min(self::MAX_BYTES, wp_max_upload_size())) . ').';
            }
            if ((int) $f['size'] > self::MAX_BYTES) {
                return 'The PDF is larger than ' . size_format(self::MAX_BYTES) . '.';
            }
            $head = (string) file_get_contents($f['tmp_name'], false, null, 0, 5);
            if (strncmp($head, '%PDF', 4) !== 0) {
                return 'That file is not a PDF.';
            }
            $read   = json_decode(wp_unslash((string) ($_POST['fm_read'] ?? '')), true);
            $pages  = array();
            foreach ((array) ($read['pages'] ?? array()) as $p) {
                $pages[] = array('w' => round((float) ($p['w'] ?? 0), 2), 'h' => round((float) ($p['h'] ?? 0), 2));
            }
            $fields = ccdf_fm_clean_fields($read['fields'] ?? array(), $pages);
            if (!$pages || !$fields) {
                return 'This PDF has no fillable fields, so it cannot be added yet. Only fillable PDFs (made with form fields, e.g. in Adobe Acrobat) can be used for now.';
            }
            $dir = ccdf_fm_dir('templates');
            if ($dir === '') {
                return 'The forms folder could not be created (uploads folder not writable).';
            }
            $file = 'tpl-' . gmdate('Ymd-His') . '-' . wp_generate_password(10, false) . '.pdf';
            if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $file)) {
                return 'The PDF could not be saved (uploads folder not writable).';
            }
            $sha = (string) hash_file('sha256', $dir . '/' . $file);
            if ($action === 'replace') {
                if (!isset($forms[$id])) {
                    @unlink($dir . '/' . $file);
                    return 'That form was not found.';
                }
                // Keep the settings of fields that are still there (same PDF field name and position).
                $old = array();
                foreach ($forms[$id]['fields'] as $of) {
                    $old[$of['id']] = $of;
                }
                foreach ($fields as &$nf) {
                    if (isset($old[$nf['id']]) && $old[$nf['id']]['name'] === $nf['name']) {
                        foreach (array('label', 'type', 'options', 'auto', 'required', 'show', 'help', 'value') as $k) {   // position and ruled lines come from the new PDF
                            $nf[$k] = $old[$nf['id']][$k];
                        }
                    }
                }
                unset($nf);
                $before = $forms[$id]['fname'];
                $forms[$id]['file']    = 'templates/' . $file;
                $forms[$id]['fname']   = mb_substr(sanitize_file_name((string) $f['name']), 0, 150);
                $forms[$id]['sha']     = $sha;
                $forms[$id]['pages']   = $pages;
                $forms[$id]['fields']  = $fields;
                $forms[$id]['updated'] = current_time('mysql');
                ccdf_fm_save_forms($forms);
                ccdf_audit('form_pdf_replaced', 'form', $id, array('title' => $forms[$id]['title'], 'before' => $before, 'after' => $forms[$id]['fname'], 'fields' => count($fields)));
                self::go_edit($id, 'New PDF saved: ' . count($fields) . ' fields read. Check the fields below.');
            }
            $id    = max(array_merge(array(0), array_keys($forms))) + 1;
            $title = mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['fm_title'] ?? ''))), 0, 150);
            if ($title === '') {
                $title = mb_substr(sanitize_text_field((string) ($read['title'] ?? '')), 0, 150) ?: preg_replace('/\.pdf$/i', '', sanitize_file_name((string) $f['name']));
            }
            $forms[$id] = array(
                'id'      => $id,
                'title'   => $title,
                'code'    => mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['fm_code'] ?? ($read['code'] ?? '')))), 0, 30),
                'desc'    => '',
                'file'    => 'templates/' . $file,
                'fname'   => mb_substr(sanitize_file_name((string) $f['name']), 0, 150),
                'sha'     => $sha,
                'pages'   => $pages,
                'fields'  => $fields,
                'access'  => array('all' => 1, 'ranks' => array()),   // visible to everyone with full access by default
                'active'  => 1,                 // in the forms index by default; switch it off to hide the form
                'sections' => array(),
                'created' => current_time('mysql'),
                'updated' => current_time('mysql'),
            );
            ccdf_fm_save_forms($forms);
            ccdf_audit('form_added', 'form', $id, array('title' => $title, 'file' => $forms[$id]['fname'], 'fields' => count($fields)));
            self::go_edit($id, 'Form added: ' . count($fields) . ' fields read from the PDF. Check the fields, choose who can use it, then turn on "In the forms index".');
        }

        if ($action === 'sections') {
            $before = ccdf_fm_sections();
            $next   = max(array_merge(array(0), array_map(function ($x) { return (int) $x['id']; }, $before))) + 1;
            $rows   = array();
            $seen   = array();
            foreach ((array) ($_POST['fm_sec'] ?? array()) as $r) {
                if (!is_array($r) || !empty($r['deleted'])) {
                    continue;
                }
                $name = mb_substr(sanitize_text_field(wp_unslash((string) ($r['name'] ?? ''))), 0, 60);
                if ($name === '') {
                    continue;
                }
                if (isset($seen[strtolower($name)])) {
                    return 'The section "' . $name . '" is in the list twice.';
                }
                $seen[strtolower($name)] = true;
                $sid = (int) ($r['id'] ?? 0);
                $rows[] = array('id' => $sid > 0 ? $sid : $next++, 'name' => $name, 'active' => !empty($r['active']) ? 1 : 0, 'order' => (int) ($r['order'] ?? 0), 'level' => !empty($r['level']) ? 1 : 0, 'parent' => 0);
            }
            // Indented rows (dragged in under a section) are its subsections: the nearest section above them.
            usort($rows, function ($a, $b) { return $a['order'] <=> $b['order']; });
            $last = 0;
            foreach ($rows as &$rw) {
                if ($rw['level'] && $last) {
                    $rw['parent'] = $last;
                } else {
                    $last = $rw['id'];
                }
                unset($rw['level']);
            }
            unset($rw);
            // A subsection's section must be a top-level section that is still in the list (one level only).
            $byid = array();
            foreach ($rows as $rw) {
                $byid[$rw['id']] = $rw;
            }
            foreach ($rows as &$rw) {
                $p = $rw['parent'];
                if (!$p || $p === $rw['id'] || !isset($byid[$p]) || !empty($byid[$p]['parent'])) {
                    $rw['parent'] = 0;
                }
            }
            unset($rw);
            // Who sees "All sections" in the Forms tab (nobody but administrators unless chosen).
            $set = ccdf_fm_settings();
            $set['all_everyone'] = !empty($_POST['fm_all_everyone']) ? 1 : 0;
            $set['all_ranks']    = array_values(array_intersect(array_map(function ($v) { return sanitize_text_field(wp_unslash((string) $v)); }, (array) ($_POST['fm_all_ranks'] ?? array())), array_map('strval', array_keys(ccdf_rank_options()))));
            update_option('ccdf_fm_settings', $set, false);
            usort($rows, function ($a, $b) { return $a['order'] <=> $b['order']; });   // subsections keep their place in the list
            $rows = array_map(function ($r) { unset($r['order']); return $r; }, $rows);
            update_option('ccdf_fm_sections', $rows, false);
            // Forms keep only sections that still exist.
            $ids = array_map(function ($x) { return (int) $x['id']; }, $rows);
            foreach ($forms as &$fx) {
                $fx['sections'] = array_values(array_intersect(array_map('intval', (array) ($fx['sections'] ?? array())), $ids));
            }
            unset($fx);
            ccdf_fm_save_forms($forms);
            ccdf_audit('forms_sections', 'settings', null, array('before' => $before, 'after' => $rows));
            self::go_edit(0, 'Sections saved.');
        }

        if ($action === 'email_ranks') {
            $before = ccdf_fm_settings();
            $ranks  = array_values(array_intersect(array_map(function ($v) { return sanitize_text_field(wp_unslash((string) $v)); }, (array) ($_POST['fm_email_ranks'] ?? array())), array_map('strval', array_keys(ccdf_rank_options()))));
            update_option('ccdf_fm_settings', array_merge(ccdf_fm_settings(), array('email_ranks' => $ranks)), false);
            ccdf_audit('forms_email_ranks', 'settings', null, array('before' => $before['email_ranks'], 'after' => $ranks));
            self::go_edit(0, 'Email ranks saved: ' . count(ccdf_fm_recipients()) . ' people can be chosen as recipients.');
        }

        if (!isset($forms[$id])) {
            return 'That form was not found.';
        }
        $form = $forms[$id];

        if ($action === 'toggle') {
            $forms[$id]['active']  = empty($form['active']) ? 1 : 0;
            $forms[$id]['updated'] = current_time('mysql');
            ccdf_fm_save_forms($forms);
            ccdf_audit($forms[$id]['active'] ? 'form_activated' : 'form_deactivated', 'form', $id, array('title' => $form['title']));
            self::go_edit(0, '"' . trim($form['code'] . ' ' . $form['title']) . '" ' . ($forms[$id]['active'] ? 'is shown in the Forms tab.' : 'is hidden from the Forms tab (it is kept; switch it on to show it again).'));
        }

        if ($action === 'delete') {
            $p = ccdf_fm_path((string) $form['file']);
            if ($p !== '') {
                @unlink($p);
            }
            unset($forms[$id]);
            ccdf_fm_save_forms($forms);
            ccdf_audit('form_deleted', 'form', $id, array('title' => $form['title']));
            self::go_edit(0, 'Form deleted.');
        }

        if ($action === 'save') {
            $before = $form;
            $form['title'] = mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['fm_title'] ?? ''))), 0, 150) ?: $form['title'];
            $form['code']  = mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['fm_code'] ?? ''))), 0, 30);
            $form['desc']  = mb_substr(sanitize_text_field(wp_unslash((string) ($_POST['fm_desc'] ?? ''))), 0, 300);
            $form['active'] = !empty($_POST['fm_active']) ? 1 : 0;
            $valid = array_map(function ($x) { return (int) $x['id']; }, ccdf_fm_sections());
            $form['sections'] = array_values(array_intersect(array_map('intval', (array) ($_POST['fm_sections'] ?? array())), $valid));
            $ranks = array_values(array_intersect(array_map(function ($v) { return sanitize_text_field(wp_unslash((string) $v)); }, (array) ($_POST['fm_ranks'] ?? array())), array_map('strval', array_keys(ccdf_rank_options()))));
            $form['access'] = array('all' => !empty($_POST['fm_all']) ? 1 : 0, 'ranks' => $ranks);
            unset($form['emails']);
            // Continuation page: another form (e.g. "5-1C Page 2") that a full box runs on to.
            $cf = !empty($_POST['fm_has_cont']) ? (int) ($_POST['fm_cont_form'] ?? 0) : 0;   // box unchecked = no continuation page
            $form['cont_form']  = ($cf && $cf !== (int) $id && isset($forms[$cf])) ? $cf : 0;
            $cb = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_POST['fm_cont_field'] ?? ''));
            $form['cont_field'] = $form['cont_form'] ? ccdf_fm_cont_box($form, $cb) : '';
            $form['cont_to']     = $form['cont_form'] ? preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_POST['fm_cont_to'] ?? '')) : '';
            $form['cont_chars']  = min(20000, max(0, (int) ($_POST['fm_cont_chars'] ?? 0)));
            $form['cont_chars2'] = min(20000, max(0, (int) ($_POST['fm_cont_chars2'] ?? 0)));
            // Fields: the settings the admin can change (position and PDF name stay as read from the PDF).
            $in    = (array) ($_POST['fm_f'] ?? array());
            $types = ccdf_fm_types();
            $autos = ccdf_fm_autofills();
            foreach ($form['fields'] as &$fd) {
                $r = (array) ($in[$fd['id']] ?? array());
                if (!$r) {
                    continue;
                }
                $fd['label'] = mb_substr(sanitize_text_field(wp_unslash((string) ($r['label'] ?? ''))), 0, 150) ?: $fd['label'];
                $t = (string) ($r['type'] ?? $fd['type']);
                $fd['type'] = isset($types[$t]) ? $t : $fd['type'];
                if ($fd['type'] === 'select') {
                    $opts = array_values(array_filter(array_map(function ($o) { return mb_substr(sanitize_text_field($o), 0, 120); }, explode('|', wp_unslash((string) ($r['options'] ?? ''))))));
                    if ($opts) {
                        $fd['options'] = array_slice(array_values(array_unique($opts)), 0, 60);
                    }
                    if (!$fd['options']) {
                        $fd['type'] = 'text';
                    }
                }
                $a = (string) ($r['auto'] ?? '');
                $fd['auto']     = isset($autos[$a]) ? $a : '';
                $fd['value']    = mb_substr(sanitize_textarea_field(wp_unslash((string) ($r['value'] ?? ''))), 0, 2000);
                $fd['required'] = !empty($r['required']) ? 1 : 0;
                $fd['show']     = !empty($r['show']) ? 1 : 0;
                $fd['help']     = mb_substr(sanitize_text_field(wp_unslash((string) ($r['help'] ?? ''))), 0, 200);
            }
            unset($fd);
            // Order on screen (drag / arrows). Fields deleted on the page (🗑️) are not in the list: take them off the form.
            $order = array_map('strval', (array) ($_POST['fm_order'] ?? array()));
            if (!empty($_POST['fm_order_sent'])) {
                $keep  = array_flip($order);
                $gone  = array_values(array_map(function ($x) { return $x['label']; }, array_filter($form['fields'], function ($x) use ($keep) { return !isset($keep[$x['id']]); })));
                $form['fields'] = array_values(array_filter($form['fields'], function ($x) use ($keep) { return isset($keep[$x['id']]); }));
                if ($gone) {
                    ccdf_audit('form_fields_deleted', 'form', $id, array('form' => trim($form['code'] . ' ' . $form['title']), 'fields' => $gone));
                }
            }
            if ($order) {
                $pos = array_flip($order);
                usort($form['fields'], function ($a, $b) use ($pos) {
                    return ($pos[$a['id']] ?? 9999) <=> ($pos[$b['id']] ?? 9999);
                });
            }
            $form['updated'] = current_time('mysql');
            $forms[$id] = $form;
            ccdf_fm_save_forms($forms);
            ccdf_audit('form_saved', 'form', $id, array('title' => $form['title'], 'active' => $form['active'], 'access' => $form['access'],
                'changed' => $before['active'] !== $form['active'] ? 'index' : null));
            self::go_edit($id, 'Form saved.' . ($form['active'] && !$form['access']['all'] && !$form['access']['ranks'] ? ' Note: no rank is chosen, so only site administrators and logbook Admins see it in the forms index.' : ''));
        }
        return 'Unknown action.';
    }

    public static function render_settings()
    {
        if (!wp_script_is('ccdf-fm-admin', 'registered')) {
            self::register_assets();
        }
        wp_enqueue_script('ccdf-fm-admin');
        $forms = ccdf_fm_forms();
        $edit  = isset($_GET['fm_edit']) ? (int) $_GET['fm_edit'] : 0;
        $url   = CCDF_Admin::url(array('ccdf_s' => 'forms'));
        echo '<style>' . self::admin_css() . '</style>';
        if ($edit && isset($forms[$edit])) {
            self::render_edit($edit, $forms[$edit]);
            return;
        }
        uasort($forms, function ($a, $b) {
            return strnatcasecmp($a['title'] . ' ' . $a['code'], $b['title'] . ' ' . $b['code']);
        });
        $rank_opts = ccdf_rank_options();
        ?>
        <div class="card">
          <h3>➕ Add a form</h3>
          <p class="muted">Add a facility form by uploading its <strong>fillable PDF</strong>. The logbook reads the form's fields; check them, choose who can use the form, and turn it on. It then appears in the <strong>📑 Forms</strong> tab of the Shift Log (the forms index), where it is filled in on screen and printed, downloaded or emailed. Filled forms are not kept on the site: only each user's draft is kept, until they clear it or for <?php echo (int) CCDF_FM_DRAFT_DAYS; ?> days.</p>
          <form method="post" action="<?php echo esc_url($url); ?>" enctype="multipart/form-data" id="fm-add-form" data-pdflib="<?php echo esc_attr(self::pdf_lib_url()); ?>">
            <?php CCDF_Admin::hidden('forms', 'add'); ?>
            <input type="hidden" name="fm_read" id="fm-read" value="">
            <div class="form-group">
              <label for="fm-pdf">Fillable PDF of the form</label>
              <input type="file" id="fm-pdf" name="fm_pdf" accept="application/pdf,.pdf" required>
              <div id="fm-read-status" class="muted" role="status" style="margin-top:6px;"></div>
            </div>
            <div class="grid-2">
              <div class="form-group"><label for="fm-title">Form title</label><input type="text" id="fm-title" name="fm_title" maxlength="150" placeholder="e.g. Incident Statement"></div>
              <div class="form-group"><label for="fm-code">Form number</label><input type="text" id="fm-code" name="fm_code" maxlength="30" placeholder="e.g. 5-1C"></div>
            </div>
            <button type="submit" id="fm-add-btn" disabled>📤 Add form and read its fields</button>
            <p class="muted" style="margin-top:8px;">Only fillable PDFs (made with form fields, e.g. in Adobe Acrobat) can be added for now. Buttons in the PDF (Clear, Save, Print, Spell Check) are left out. Largest file: <?php echo esc_html(size_format(min(self::MAX_BYTES, wp_max_upload_size()))); ?>.</p>
          </form>
        </div>

        <div class="card">
          <h3>📑 Forms index (<?php echo count($forms); ?>)</h3>
          <?php if (!$forms): ?>
            <p class="muted">No forms yet. Add the first one above.</p>
          <?php else: ?>
          <p class="muted" style="margin:0 0 6px;">Click a column heading to sort the list (click again to reverse).</p>
          <div class="table-wrap"><table id="fm-index-table" class="fm-sortable">
            <thead><tr><th data-sort="text" tabindex="0">Form</th><th data-sort="text" tabindex="0">Sections</th><th data-sort="num" tabindex="0">Fields</th><th data-sort="text" tabindex="0">Who can use it</th><th data-sort="text" tabindex="0">Shown in the Forms tab</th><th style="width:1%;">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($forms as $id => $f):
                $acc = $f['access'];
                $who = !empty($acc['all']) ? 'Everyone with full access' : ($acc['ranks'] ? implode(', ', array_map(function ($r) use ($rank_opts) { return $rank_opts[$r] ?? $r; }, $acc['ranks'])) : 'Admins only (no rank chosen)');
                $nf  = count(array_filter($f['fields'], function ($x) { return !empty($x['show']) && $x['type'] !== 'fixed'; })); ?>
              <tr>
                <td data-v="<?php echo esc_attr(strtolower($f['title'] . ' ' . $f['code'])); ?>"><strong><?php echo esc_html(trim($f['code'] . ' ' . $f['title'])); ?></strong><?php if ($f['desc'] !== ''): ?><br><span class="muted" style="font-size:12px;"><?php echo esc_html($f['desc']); ?></span><?php endif; ?><?php if (!empty($f['cont_form']) && isset($forms[$f['cont_form']])): ?><br><span class="muted" style="font-size:12px;">📄 Continues on <?php echo esc_html(trim($forms[$f['cont_form']]['code'] . ' ' . $forms[$f['cont_form']]['title'])); ?></span><?php endif; ?></td>
                <td><?php $sn = array(); $sxa = ccdf_fm_sections(); foreach ($sxa as $sx) { if (in_array((int) $sx['id'], array_map('intval', (array) ($f['sections'] ?? array())), true)) { $sn[] = ccdf_fm_section_label($sx, $sxa); } } echo $sn ? esc_html(implode(', ', $sn)) : '<span class="muted">Other</span>'; ?></td>
                <td><?php echo (int) $nf; ?></td>
                <td><?php echo esc_html($who); ?></td>
                <td data-v="<?php echo !empty($f['active']) ? 'a' : 'b'; ?>">
                  <form method="post" action="<?php echo esc_url($url); ?>" class="fm-switch-form">
                    <?php CCDF_Admin::hidden('forms', 'toggle'); ?><input type="hidden" name="fm_id" value="<?php echo (int) $id; ?>">
                    <label class="fm-switch" title="<?php echo !empty($f['active']) ? 'Shown: switch off to hide it from the Forms tab (it is kept here)' : 'Hidden: switch on to show it in the Forms tab'; ?>"><input type="checkbox" role="switch"<?php checked(!empty($f['active'])); ?> onchange="this.form.submit()" aria-label="Show <?php echo esc_attr(trim($f['code'] . ' ' . $f['title'])); ?> in the Forms tab"><span class="fm-slider" aria-hidden="true"></span><span class="fm-switch-t"><?php echo !empty($f['active']) ? 'Shown' : 'Hidden'; ?></span></label>
                  </form>
                </td>
                <td style="min-width:150px;"><div class="actions">
                  <a class="btn btn-secondary btn-small" href="<?php echo esc_url(CCDF_Admin::url(array('ccdf_s' => 'forms', 'fm_edit' => $id))); ?>">✏️ Edit</a>
                  <form method="post" action="<?php echo esc_url($url); ?>" style="display:inline;" data-confirm="Delete the form &quot;<?php echo esc_attr(trim($f['code'] . ' ' . $f['title'])); ?>&quot;? This removes it and its blank PDF and cannot be undone.">
                    <?php CCDF_Admin::hidden('forms', 'delete'); ?><input type="hidden" name="fm_id" value="<?php echo (int) $id; ?>">
                    <button type="submit" class="btn-danger btn-small">🗑️ Delete</button>
                  </form>
                </div></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="card">
          <h3>🗂️ Sections of the forms index</h3>
          <p class="muted">The forms index is sorted into these sections (e.g. Shift, Supervisor, Central Control), and sections can have subsections (e.g. Supervisor › Admin, Supervisor › Transport). Each form is placed in one or more sections on its own page; forms in none are listed under <em>Other</em>. Uncheck <strong>Show</strong> to hide a section without losing it. <strong>🔤 Sort A–Z</strong> puts them in alphabetical order; drag ⠿ or use ▲ ▼ to fine-tune, then save. The forms inside each section are always listed alphabetically by title.</p>
          <form method="post" action="<?php echo esc_url($url); ?>" id="fm-sec-form">
            <?php CCDF_Admin::hidden('forms', 'sections'); ?>
            <div class="table-wrap"><table class="fm-fields fm-secs">
              <thead><tr><th style="width:30px;"></th><th>Section <span class="muted" style="font-weight:400;">(drag ⠿ to the right, under a section, to make it a subsection)</span></th><th style="width:70px;">Show</th><th style="width:210px;"></th></tr></thead>
              <tbody id="fm-sec-rows">
              <?php
              // Each section followed by its subsections (indented).
              $all_secs = ccdf_fm_sections(); $tree = array();
              foreach ($all_secs as $sx0) { if (empty($sx0['parent'])) { $tree[] = $sx0; foreach ($all_secs as $kx) { if ((int) $kx['parent'] === (int) $sx0['id']) { $tree[] = $kx; } } } }
              foreach ($tree as $i => $sx): ?>
                <tr class="bi-col-row fm-sec-row<?php echo !empty($sx['parent']) ? ' is-sub' : ''; ?>" data-level="<?php echo !empty($sx['parent']) ? 1 : 0; ?>">
                  <td class="bi-col-drag" title="Drag up or down to move; drag to the right under a section to make it a subsection, to the left to make it a section">&#x283F;<input type="hidden" name="fm_sec[<?php echo (int) $i; ?>][level]" value="<?php echo !empty($sx['parent']) ? 1 : 0; ?>" class="fm-lvl"><input type="hidden" name="fm_sec[<?php echo (int) $i; ?>][order]" value="<?php echo (int) $i; ?>" class="fm-ord"><input type="hidden" name="fm_sec[<?php echo (int) $i; ?>][id]" value="<?php echo (int) $sx['id']; ?>"><input type="hidden" name="fm_sec[<?php echo (int) $i; ?>][deleted]" value="" class="fm-del"></td>
                  <td class="fm-sec-name"><span class="fm-sub-mark" aria-hidden="true">↳</span><input type="text" name="fm_sec[<?php echo (int) $i; ?>][name]" maxlength="60" value="<?php echo esc_attr($sx['name']); ?>" aria-label="Section name"></td>
                  <td style="text-align:center;"><input type="checkbox" name="fm_sec[<?php echo (int) $i; ?>][active]" value="1"<?php checked(!empty($sx['active'])); ?> aria-label="Show"></td>
                  <td class="actions" style="white-space:nowrap;"><button type="button" class="btn-secondary btn-small fm-out" title="Make it a section" aria-label="Make it a section">⇤</button><button type="button" class="btn-secondary btn-small fm-in" title="Make it a subsection of the section above" aria-label="Make it a subsection">⇥</button><button type="button" class="btn-secondary btn-small fm-up" aria-label="Move up">▲</button><button type="button" class="btn-secondary btn-small fm-down" aria-label="Move down">▼</button><button type="button" class="btn-danger btn-small fm-remove">Remove</button></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table></div>
            <template id="fm-sec-tpl"><tr class="bi-col-row fm-sec-row" data-level="0"><td class="bi-col-drag" title="Drag up or down to move; drag to the right under a section to make it a subsection">&#x283F;<input type="hidden" name="fm_sec[__I__][level]" value="0" class="fm-lvl"><input type="hidden" name="fm_sec[__I__][order]" value="__I__" class="fm-ord"><input type="hidden" name="fm_sec[__I__][id]" value="0"><input type="hidden" name="fm_sec[__I__][deleted]" value="" class="fm-del"></td><td class="fm-sec-name"><span class="fm-sub-mark" aria-hidden="true">↳</span><input type="text" name="fm_sec[__I__][name]" maxlength="60" value="" aria-label="Section name" placeholder="e.g. Medical"></td><td style="text-align:center;"><input type="checkbox" name="fm_sec[__I__][active]" value="1" checked aria-label="Show"></td><td class="actions" style="white-space:nowrap;"><button type="button" class="btn-secondary btn-small fm-out" title="Make it a section" aria-label="Make it a section">⇤</button><button type="button" class="btn-secondary btn-small fm-in" title="Make it a subsection of the section above" aria-label="Make it a subsection">⇥</button><button type="button" class="btn-secondary btn-small fm-up" aria-label="Move up">▲</button><button type="button" class="btn-secondary btn-small fm-down" aria-label="Move down">▼</button><button type="button" class="btn-danger btn-small fm-remove">Remove</button></td></tr></template>
            <?php $fset = ccdf_fm_settings(); $all_r = array_map('strval', (array) $fset['all_ranks']); ?>
            <h4 style="margin-top:16px;">Who sees “All sections”</h4>
            <p class="muted" style="margin:0 0 6px;">In the 📑 Forms tab, “All sections” shows every section at once. Off by default (for everyone, administrators too): users see one section at a time, their default section first.</p>
            <label class="check"><input type="checkbox" name="fm_all_everyone" value="1"<?php checked(!empty($fset['all_everyone'])); ?>> Everyone with full logbook access</label>
            <div class="fm-ranks" style="margin-top:6px;">
              <?php foreach ($rank_opts as $rk => $rl): ?>
                <label class="check"><input type="checkbox" name="fm_all_ranks[]" value="<?php echo esc_attr($rk); ?>"<?php checked(in_array((string) $rk, $all_r, true)); ?>> <?php echo esc_html($rl); ?></label>
              <?php endforeach; ?>
            </div>
            <div class="fm-btnrow" style="margin-top:10px;"><button type="button" class="btn-secondary" id="fm-sec-add">➕ Add section</button><button type="button" class="btn-secondary" id="fm-sec-az" title="Put the sections in alphabetical order; then fine-tune with ▲ ▼ and save">🔤 Sort A–Z</button><button type="submit">💾 Save sections</button></div>
            <p class="muted" style="margin-top:6px;">To make a subsection (e.g. Supervisor › Transport), drag its ⠿ under the section and to the right so it is indented (or use ⇥); drag it back to the left (or ⇤) to make it a section again. Dragging a section takes its subsections with it.</p>
          </form>
        </div>

        <?php
        $em = array_map('strval', (array) ccdf_fm_settings()['email_ranks']);
        $rc = ccdf_fm_recipients();
        ?>
        <div class="card">
          <h3>✉️ Who forms can be emailed to</h3>
          <p class="muted">When a user clicks <strong>✉️ Email</strong> on a filled form, they choose one person from the facility accounts with these ranks (A/S, S/S and SCO). It is sent from the user's account email; nothing is kept on the site.</p>
          <form method="post" action="<?php echo esc_url($url); ?>">
            <?php CCDF_Admin::hidden('forms', 'email_ranks'); ?>
            <div class="fm-ranks">
              <?php if (!$rank_opts): ?><span class="muted">No ranks found in the rank_field profile field.</span><?php endif; ?>
              <?php foreach ($rank_opts as $rk => $rl): ?>
                <label class="check"><input type="checkbox" name="fm_email_ranks[]" value="<?php echo esc_attr($rk); ?>"<?php checked(in_array((string) $rk, $em, true)); ?>> <?php echo esc_html($rl); ?></label>
              <?php endforeach; ?>
            </div>
            <p class="muted" style="margin:8px 0;"><?php echo count($rc); ?> people can be chosen now<?php echo $rc ? ': ' . esc_html(implode(', ', array_map(function ($r) { return $r['name']; }, array_slice($rc, 0, 12)))) . (count($rc) > 12 ? ' …' : '') : ' (no one has these ranks on their profile yet)'; ?>.</p>
            <button type="submit">💾 Save email ranks</button>
          </form>
        </div>
        <?php
    }

    private static function render_edit($id, $f)
    {
        $url       = CCDF_Admin::url(array('ccdf_s' => 'forms', 'fm_edit' => $id));
        $rank_opts = ccdf_rank_options();
        $types     = ccdf_fm_types();
        $autos     = ccdf_fm_autofills();
        $blank     = add_query_arg(array('form' => $id, 'v' => substr((string) $f['sha'], 0, 10)), admin_url('admin-ajax.php?action=ccdf_fm_file'));
        ?>
        <p><a href="<?php echo esc_url(CCDF_Admin::url(array('ccdf_s' => 'forms'))); ?>" class="btn btn-secondary btn-small">⬅ Back to the forms index</a></p>
        <form method="post" action="<?php echo esc_url($url); ?>" id="fm-edit-form" data-pdflib="<?php echo esc_attr(self::pdf_lib_url()); ?>" data-pdfjs="<?php echo esc_attr(self::pdf_js_url()); ?>" data-pdfworker="<?php echo esc_attr(self::pdf_worker_url()); ?>" data-blank="<?php echo esc_attr($blank); ?>" data-fields="<?php echo esc_attr(wp_json_encode(array_values($f['fields']))); ?>" data-auto="<?php echo esc_attr(wp_json_encode(self::auto_values())); ?>">
          <?php CCDF_Admin::hidden('forms', 'save'); ?>
          <input type="hidden" name="fm_id" value="<?php echo (int) $id; ?>">
          <input type="hidden" name="fm_order_sent" value="1">
          <div class="card">
            <h3>✏️ <?php echo esc_html(trim($f['code'] . ' ' . $f['title'])); ?></h3>
            <p class="muted">PDF: <?php echo esc_html($f['fname']); ?> &middot; <?php echo count($f['pages']); ?> page(s) &middot; <?php echo count($f['fields']); ?> fields &middot; <a href="<?php echo esc_url($blank); ?>" target="_blank" rel="noopener">📄 Open the blank form</a></p>
            <div class="grid-2">
              <div class="form-group"><label for="fm-title">Form title</label><input type="text" id="fm-title" name="fm_title" maxlength="150" value="<?php echo esc_attr($f['title']); ?>" required></div>
              <div class="form-group"><label for="fm-code">Form number</label><input type="text" id="fm-code" name="fm_code" maxlength="30" value="<?php echo esc_attr($f['code']); ?>"></div>
            </div>
            <div class="form-group"><label for="fm-desc">Description in the forms index (optional)</label><input type="text" id="fm-desc" name="fm_desc" maxlength="300" value="<?php echo esc_attr($f['desc']); ?>" placeholder="e.g. A written statement from anyone involved in or witnessing an incident"></div>
            <label class="fm-switch"><input type="checkbox" role="switch" name="fm_active" value="1"<?php checked(!empty($f['active'])); ?>><span class="fm-slider" aria-hidden="true"></span> <strong>Shown in the 📑 Forms tab</strong>&nbsp;(to the people chosen below; switch off to hide it)</label>

            <h4 style="margin-top:16px;">Sections</h4>
            <p class="muted" style="margin:0 0 6px;">Where the form is listed in the forms index (one or more). None checked = <em>Other</em>.</p>
            <div class="fm-ranks">
              <?php $fsec = array_map('intval', (array) ($f['sections'] ?? array())); $secs_all = ccdf_fm_sections(); foreach ($secs_all as $sx): ?>
                <label class="check"><input type="checkbox" name="fm_sections[]" value="<?php echo (int) $sx['id']; ?>"<?php checked(in_array((int) $sx['id'], $fsec, true)); ?>> <?php echo esc_html(ccdf_fm_section_label($sx, $secs_all)); ?><?php echo empty($sx['active']) ? ' <span class="muted">(hidden)</span>' : ''; ?></label>
              <?php endforeach; ?>
            </div>

            <h4 style="margin-top:16px;">Who can use this form</h4>
            <label class="check"><input type="checkbox" name="fm_all" value="1" id="fm-all"<?php checked(!empty($f['access']['all'])); ?>> Everyone with full logbook access</label>
            <p class="muted" style="margin:6px 0;">Or only these ranks (site administrators and logbook Admins can always use every form; read-only accounts never):</p>
            <div class="fm-ranks">
              <?php if (!$rank_opts): ?><span class="muted">No ranks found in the rank_field profile field.</span><?php endif; ?>
              <?php foreach ($rank_opts as $rk => $rl): ?>
                <label class="check"><input type="checkbox" name="fm_ranks[]" value="<?php echo esc_attr($rk); ?>"<?php checked(in_array((string) $rk, array_map('strval', $f['access']['ranks']), true)); ?>> <?php echo esc_html($rl); ?></label>
              <?php endforeach; ?>
            </div>

            <?php $has_cont = !empty($f['cont_form']); ?>
            <label class="check" style="margin-top:16px;"><input type="checkbox" name="fm_has_cont" value="1" id="fm-has-cont"<?php checked($has_cont); ?> aria-controls="fm-cont-box" aria-expanded="<?php echo $has_cont ? 'true' : 'false'; ?>"> <strong>📄 Continuation page</strong> (the writing box runs on to another page when it is full)</label>
            <div class="fm-cont-box" id="fm-cont-box" role="group" aria-label="Continuation page"<?php echo $has_cont ? '' : ' hidden'; ?>>
            <h4 style="margin-top:0;">📄 Continuation page</h4>
            <p class="muted" style="margin:0 0 6px;">For a form whose writing box can run out of space (e.g. the narrative of the 5-1C). Add the continuation sheet as its own form (e.g. "5-1C Page 2"; once chosen here it is not listed in the Forms tab by itself) and choose it here. When the box is full, the user is offered the next page: its box carries on the writing, and the fields with the same name as on this form are copied from it. The box keeps its size and print size; it never shrinks or scrolls. Page 3, 4 … are more copies of the continuation sheet.</p>
            <?php $all_forms = ccdf_fm_forms(); $areas = array_filter($f['fields'], 'ccdf_fm_is_writing_box'); ?>
            <div class="grid-2">
              <div class="form-group"><label for="fm-cont-form">When the box is full, continue on</label>
                <select id="fm-cont-form" name="fm_cont_form">
                  <option value="0">— no continuation page —</option>
                  <?php foreach ($all_forms as $ofid => $of): if ((int) $ofid === (int) $id) { continue; } ?>
                    <option value="<?php echo (int) $ofid; ?>"<?php selected((int) ($f['cont_form'] ?? 0), (int) $ofid); ?>><?php echo esc_html(trim($of['code'] . ' ' . $of['title'])); ?></option>
                  <?php endforeach; ?>
                </select></div>
              <div class="form-group"><label for="fm-cont-field">Box that continues</label>
                <select id="fm-cont-field" name="fm_cont_field">
                  <?php if (!$areas): ?><option value="">— this form has no box of several lines —</option><?php endif; ?>
                  <?php $cbox = ccdf_fm_cont_box($f, (string) ($f['cont_field'] ?? '')); foreach ($areas as $ad): ?>
                    <option value="<?php echo esc_attr($ad['id']); ?>"<?php selected($cbox, $ad['id']); ?>><?php echo esc_html($ad['label']); ?></option>
                  <?php endforeach; ?>
                </select></div>
            </div>
            <?php
            $cmap = array();
            foreach ($all_forms as $ofid => $of) {
                if ((int) $ofid === (int) $id) {
                    continue;
                }
                $cmap[(int) $ofid] = array_values(array_map(function ($x) { return array('id' => $x['id'], 'label' => $x['label']); }, array_filter($of['fields'], 'ccdf_fm_is_writing_box')));
            }
            $ck = ccdf_fm_cont(array_merge($f, array('id' => $id)));
            ?>
            <div class="form-group"><label for="fm-cont-to">Box on the continuation page that the writing carries on in</label>
              <select id="fm-cont-to" name="fm_cont_to" data-map="<?php echo esc_attr(wp_json_encode($cmap)); ?>" data-cur="<?php echo esc_attr($ck ? $ck['to'] : ''); ?>"></select>
              <small class="muted" style="display:block;">Automatic: the box with the same PDF name, else the largest writing box on that page. It is always written from its top line.</small></div>
            <script>(function(){var f=document.getElementById('fm-cont-form'),t=document.getElementById('fm-cont-to');if(!f||!t)return;var m=JSON.parse(t.getAttribute('data-map')||'{}');function fill(){var l=m[f.value]||[],cur=t.getAttribute('data-cur');t.innerHTML='';if(!l.length){var o=document.createElement('option');o.value='';o.textContent=f.value==='0'?'— choose the continuation page first —':'— that form has no writing box —';t.appendChild(o);return;}l.forEach(function(b){var o=document.createElement('option');o.value=b.id;o.textContent=b.label;if(b.id===cur)o.selected=true;t.appendChild(o);});}f.addEventListener('change',function(){t.setAttribute('data-cur','');fill();});fill();})();</script>
            <div class="grid-2">
              <div class="form-group"><label for="fm-cont-chars">Characters that fit in the box on this form</label>
                <input type="number" id="fm-cont-chars" name="fm_cont_chars" min="0" max="20000" step="1" value="<?php echo (int) ($f['cont_chars'] ?? 0) ?: ''; ?>" placeholder="automatic" style="max-width:160px;">
                <small class="muted" style="display:block;">e.g. 1834. Blank = as many as fit at the box's print size. The writing stops there (at the end of a word) and goes on to the next page.</small></div>
              <div class="form-group"><label for="fm-cont-chars2">Characters that fit in the box on the continuation page</label>
                <input type="number" id="fm-cont-chars2" name="fm_cont_chars2" min="0" max="20000" step="1" value="<?php echo (int) ($f['cont_chars2'] ?? 0) ?: ''; ?>" placeholder="automatic" style="max-width:160px;">
                <small class="muted" style="display:block;">Blank = as many as fit there.</small></div>
            </div>
            </div>
            <script>(function(){var c=document.getElementById('fm-has-cont'),b=document.getElementById('fm-cont-box');if(!c||!b)return;c.addEventListener('change',function(){b.hidden=!c.checked;c.setAttribute('aria-expanded',c.checked?'true':'false');if(c.checked){var s=document.getElementById('fm-cont-form');if(s)s.focus();}});})();</script>
          </div>

          <div class="card">
            <h3>Fields</h3>
            <p class="muted">Read from the PDF. <strong>Label</strong> is what the user sees on screen; <strong>Type</strong> picks the input (Fixed = printed as it is, not changed); <strong>Fill in automatically</strong> puts a value in for the user, who can still change it; <strong>Default</strong> is pre-filled text. Uncheck <strong>Show</strong> to leave a field off the screen (it prints its Default, or stays blank, e.g. for signatures done by hand). Drag ⠿ or use ▲ ▼ to set the order on screen.</p>
            <div class="table-wrap"><table class="fm-fields">
              <thead><tr><th style="width:30px;"></th><th>Label on screen<br><span class="muted" style="font-weight:400;font-size:11px;">PDF field</span></th><th>Type</th><th>Choices (dropdown)</th><th>Fill in automatically</th><th>Default</th><th style="width:70px;">Required</th><th style="width:60px;">Show</th><th style="width:110px;"></th></tr></thead>
              <tbody id="fm-field-rows">
              <?php foreach ($f['fields'] as $fd): $n = 'fm_f[' . $fd['id'] . ']'; ?>
                <tr class="bi-col-row" data-id="<?php echo esc_attr($fd['id']); ?>">
                  <td class="bi-col-drag" title="Drag to change the order">&#x283F;<input type="hidden" name="fm_order[]" value="<?php echo esc_attr($fd['id']); ?>"></td>
                  <td><input type="text" name="<?php echo esc_attr($n); ?>[label]" maxlength="150" value="<?php echo esc_attr($fd['label']); ?>" aria-label="Label"><br><span class="muted mono" style="font-size:11px;letter-spacing:0;"><?php echo esc_html($fd['name']); ?> &middot; p<?php echo (int) $fd['page'] + 1; ?></span></td>
                  <td><select name="<?php echo esc_attr($n); ?>[type]" aria-label="Type"><?php foreach ($types as $tk => $tl): ?><option value="<?php echo esc_attr($tk); ?>"<?php selected($fd['type'], $tk); ?>><?php echo esc_html($tl); ?></option><?php endforeach; ?></select></td>
                  <td class="fm-choices-cell"><input type="hidden" name="<?php echo esc_attr($n); ?>[options]" value="<?php echo esc_attr(implode('|', $fd['options'])); ?>" class="fm-opts"></td>
                  <td><select name="<?php echo esc_attr($n); ?>[auto]" aria-label="Fill in automatically"><?php foreach ($autos as $ak => $al): ?><option value="<?php echo esc_attr($ak); ?>"<?php selected($fd['auto'], $ak); ?>><?php echo esc_html($al); ?></option><?php endforeach; ?></select></td>
                  <td><input type="text" name="<?php echo esc_attr($n); ?>[value]" maxlength="2000" value="<?php echo esc_attr($fd['value']); ?>" aria-label="Default"></td>
                  <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[required]" value="1"<?php checked(!empty($fd['required'])); ?> aria-label="Required"></td>
                  <td style="text-align:center;"><input type="checkbox" name="<?php echo esc_attr($n); ?>[show]" value="1"<?php checked(!empty($fd['show'])); ?> aria-label="Show"></td>
                  <td class="actions" style="white-space:nowrap;"><button type="button" class="btn-secondary btn-small fm-up" aria-label="Move up">▲</button><button type="button" class="btn-secondary btn-small fm-down" aria-label="Move down">▼</button><button type="button" class="btn-danger btn-small fm-field-del" title="Delete this field (it is taken off the form when you save)" aria-label="Delete field <?php echo esc_attr($fd['label']); ?>">🗑️</button></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table></div>
            <div class="fm-btnrow" style="margin-top:12px;">
              <button type="submit">💾 Save form</button>
              <button type="button" class="btn-secondary fm-preview-btn" id="fm-admin-preview">👁️ Preview</button>
            </div>
            <div id="fm-admin-preview-box"></div>
            <p class="muted" style="margin-top:6px;">👁️ Preview shows what prints before anyone types: fixed text, defaults, and the values filled in automatically (shown for you). It uses the settings on this page, also before they are saved.</p>
          </div>
        </form>

        <div class="card">
          <h3>🔁 Replace the PDF</h3>
          <form method="post" action="<?php echo esc_url($url); ?>" enctype="multipart/form-data" id="fm-add-form" data-pdflib="<?php echo esc_attr(self::pdf_lib_url()); ?>">
            <?php CCDF_Admin::hidden('forms', 'replace'); ?>
            <input type="hidden" name="fm_id" value="<?php echo (int) $id; ?>">
            <input type="hidden" name="fm_read" id="fm-read" value="">
            <p class="muted">For a new revision of the same form. Fields with the same name keep their settings.</p>
            <input type="file" id="fm-pdf" name="fm_pdf" accept="application/pdf,.pdf" required>
            <div id="fm-read-status" class="muted" role="status" style="margin:6px 0;"></div>
            <button type="submit" id="fm-add-btn" class="btn-secondary" disabled>🔁 Replace the PDF</button>
          </form>
        </div>

        <div class="card">
          <h3>🗑️ Delete this form</h3>
          <form method="post" action="<?php echo esc_url($url); ?>" data-confirm="Delete this form? This cannot be undone.">
            <?php CCDF_Admin::hidden('forms', 'delete'); ?>
            <input type="hidden" name="fm_id" value="<?php echo (int) $id; ?>">
            <p class="muted">Removes the form and its blank PDF. To keep it but hide it, uncheck <em>In the forms index</em> instead. Users' drafts of a deleted form are removed within <?php echo (int) CCDF_FM_DRAFT_DAYS; ?> days.</p>
            <button type="submit" class="btn-danger">🗑️ Delete form</button>
          </form>
        </div>
        <?php
    }

    private static function admin_css()
    {
        return '.ccdf .fm-ranks{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:2px 12px;padding:6px 8px;border:1px solid var(--border);border-radius:6px;max-width:760px}'
            . '.ccdf .fm-ranks .check{font-weight:400;margin:2px 0}'
            . '.ccdf .fm-fields td{vertical-align:top}.ccdf .fm-fields input[type=text],.ccdf .fm-fields select{min-width:110px;width:100%}'
            . '.ccdf .fm-fields .bi-col-drag{cursor:grab;user-select:none;text-align:center;color:var(--muted)}'
            . '.ccdf .fm-fields tr.dragging{opacity:.5}'
            . '.ccdf .fm-pages{display:grid;gap:14px;justify-items:center;padding:14px;margin-top:10px;background:rgba(127,127,127,.12);border:1px solid var(--border);border-radius:8px}'
            . '.ccdf .fm-switch-form{margin:0}.ccdf .fm-switch{display:inline-flex;align-items:center;gap:8px;cursor:pointer;margin:4px 0;font-weight:400}'
            . '.ccdf .fm-switch input{position:absolute;opacity:0;width:1px;height:1px}.ccdf .fm-slider{position:relative;flex:0 0 auto;width:40px;height:22px;border-radius:999px;background:#9ca3af;transition:background .15s}'
            . '.ccdf .fm-slider::after{content:"";position:absolute;top:3px;left:3px;width:16px;height:16px;border-radius:50%;background:#fff;transition:left .15s;box-shadow:0 1px 2px rgba(0,0,0,.3)}'
            . '.ccdf .fm-switch input:checked+.fm-slider{background:#16a34a}.ccdf .fm-switch input:checked+.fm-slider::after{left:21px}.ccdf .fm-switch input:focus-visible+.fm-slider{outline:2px solid var(--accent,#2563eb);outline-offset:2px}'
            . '.ccdf .fm-sec-name{display:flex;align-items:center;gap:6px}.ccdf .fm-sub-mark{display:none;color:var(--muted);font-weight:700}'
            . '.ccdf .fm-sec-row.is-sub .fm-sec-name{padding-left:34px}.ccdf .fm-sec-row.is-sub .fm-sub-mark{display:inline}'
            . '.ccdf .fm-sec-row.drop-in td{box-shadow:inset 0 3px 0 #16a34a}.ccdf .fm-sec-row.drop-in .fm-sec-name{padding-left:34px}.ccdf #fm-sec-rows tr.dragging{opacity:.5}'
            . '.ccdf .fm-cont-box{margin:8px 0 4px;padding:12px 14px;border:1px solid var(--border);border-left:4px solid var(--accent,#1d4ed8);border-radius:10px;background:var(--surface-2,rgba(127,127,127,.06));box-shadow:0 4px 14px rgba(0,0,0,.12)}'
            . '.ccdf .fm-choices-cell [hidden]{display:none !important}'
            . '.ccdf .fm-choices-cell{min-width:190px}.ccdf .fm-opts-preview{width:100%;margin-bottom:4px}.ccdf .fm-opts-box{display:grid;gap:4px;margin-top:6px;padding:6px;border:1px solid var(--border);border-radius:6px}'
            . '.ccdf .fm-opt{display:flex;gap:3px;align-items:center}.ccdf .fm-opt input{flex:1;min-width:90px}.ccdf .fm-opt button{padding:2px 6px}.ccdf .fm-del-note{color:#b45309;font-weight:600}'
            . '.ccdf .fm-btnrow{display:flex !important;flex-wrap:wrap;gap:10px;position:static !important;left:auto !important;visibility:visible !important;opacity:1 !important}'
            . '.ccdf .fm-sortable th[data-sort]{cursor:pointer;user-select:none;white-space:nowrap}.ccdf .fm-sortable th[data-sort]::after{content:" \\2195";opacity:.4;font-size:.8em}'
            . '.ccdf .fm-sortable th[aria-sort=ascending]::after{content:" \\25B2";opacity:.9}.ccdf .fm-sortable th[aria-sort=descending]::after{content:" \\25BC";opacity:.9}'
            . '.ccdf .fm-page{display:block;width:100%;max-width:900px;height:auto;background:#fff;box-shadow:0 2px 10px rgba(0,0,0,.25)}';
    }
}
