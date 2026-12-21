<?php
/**
 * Shared helpers (ported from config.php / index.php / admin_control.php of the standalone app).
 */

if (!defined('ABSPATH')) {
    exit;
}

/** True only for a real calendar date in YYYY-MM-DD form. */
function ccdf_valid_date($s)
{
    if (!is_string($s)) {
        return false;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

/** MM/DD/YYYY -> YYYY-MM-DD, '' for empty input, null for invalid. */
function ccdf_mdy_to_db($v)
{
    $v = trim((string) $v);
    if ($v === '') {
        return '';
    }
    if (ccdf_valid_date($v)) {          // YYYY-MM-DD from a date picker
        return $v;
    }
    if (!preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $v, $m) || !checkdate((int) $m[1], (int) $m[2], (int) $m[3])) {
        return null;
    }
    return sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]);
}

function ccdf_fmt_date($db)
{
    $p = explode('-', (string) $db);
    return count($p) === 3 ? $p[1] . '/' . $p[2] . '/' . $p[0] : (string) $db;
}

/** Stored UTC datetime -> site time zone string. */
function ccdf_local_time($gmt, $fmt = 'm/d/Y H:i')
{
    return $gmt ? get_date_from_gmt($gmt, $fmt) : '';
}

/**
 * Client IP for the audit log. Only REMOTE_ADDR is trusted unless wp-config.php defines
 * CCDF_CLIENT_IP_HEADER (e.g. 'HTTP_CF_CONNECTING_IP') for a proxy that always overwrites that header.
 */
function ccdf_client_ip()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    if (defined('CCDF_CLIENT_IP_HEADER') && CCDF_CLIENT_IP_HEADER !== '' && !empty($_SERVER[CCDF_CLIENT_IP_HEADER])) {
        $candidate = trim(explode(',', (string) $_SERVER[CCDF_CLIENT_IP_HEADER])[0]);
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            $ip = $candidate;
        }
    }
    return substr($ip, 0, 45);
}

/** Write an entry to the audit log (created_at is stored in UTC). */
function ccdf_audit($action, $target_type = null, $target_id = null, $details = null)
{
    global $wpdb;
    $ctx = CCDF_Auth::ctx();
    if ($details !== null && !is_string($details)) {
        $details = wp_json_encode($details);
    }
    $wpdb->insert(CCDF_DB::t('admin_audit_log'), array(
        'admin_user_id' => ($ctx && $ctx['id']) ? (int) $ctx['id'] : null,
        'action'        => substr((string) $action, 0, 50),
        'target_type'   => $target_type,
        'target_id'     => $target_id,
        'details'       => $details,
        'ip_address'    => ccdf_client_ip(),
        'created_at'    => gmdate('Y-m-d H:i:s'),
    ));
}

/** Count-form fields per post: Pod C-F => C1-C6 ... F1-F6, H-Unit => HA-HF. Other posts have no count form. */
function ccdf_count_labels($unit)
{
    $labels = array();
    if (preg_match('/^\s*pod\s+([c-f])\s*$/i', (string) $unit, $m)) {
        $l = strtoupper($m[1]);
        $labels = array($l . '1', $l . '2', $l . '3', $l . '4', $l . '5', $l . '6');
    } elseif (preg_match('/^\s*h[\s-]*unit\s*$/i', (string) $unit)) {
        $labels = array('HA', 'HB', 'HC', 'HD', 'HE', 'HF');
    }
    /** Filter: change which count fields a post uses. Labels must match /^[A-Z0-9]{1,4}$/. */
    $labels = (array) apply_filters('ccdf_count_labels', $labels, $unit);
    return array_values(array_filter($labels, function ($l) {
        return is_string($l) && preg_match('/^[A-Z0-9]{1,4}$/', $l);
    }));
}

// ---------------------------------------------------------------- rank (profile field "rank_field")
/**
 * User meta keys that can hold the rank, first match wins: the "User Registration & Membership" field
 * rank_field (stored as user_registration_rank_field), then the older field rank_field (Advanced Custom
 * Fields / Profile Builder). Filter: ccdf_rank_meta_keys.
 */
function ccdf_rank_meta_keys()
{
    return (array) apply_filters('ccdf_rank_meta_keys', array('user_registration_rank_field', 'rank_field'));
}

/** The user's rank value ('' if none). */
function ccdf_user_rank($user_id)
{
    foreach (ccdf_rank_meta_keys() as $k) {
        $v = get_user_meta((int) $user_id, $k, true);
        if (is_array($v)) {
            $v = reset($v);
        }
        $v = trim((string) $v);
        if ($v !== '') {
            return $v;
        }
    }
    return '';
}

/** Saves the rank where User Registration & Membership keeps it (and the older key, so both agree). */
function ccdf_set_user_rank($user_id, $value)
{
    $value = (string) $value;
    foreach (array_unique(array_merge(array('user_registration_rank_field'), ccdf_rank_meta_keys())) as $k) {
        if ((string) get_user_meta((int) $user_id, $k, true) !== $value) {
            update_user_meta((int) $user_id, $k, $value);
        }
    }
}

/** Choices of a "User Registration & Membership" form field named rank_field (array value => label). */
function ccdf_ur_rank_options()
{
    $out   = array();
    $names = array('rank_field', 'user_registration_rank_field');
    $posts = get_posts(array('post_type' => 'user_registration', 'post_status' => 'any', 'numberposts' => 50, 'suppress_filters' => true));
    $walk  = function ($node) use (&$walk, &$out, $names) {
        if (!is_array($node) || $out) {
            return;
        }
        $gs = isset($node['general_setting']) ? (array) $node['general_setting'] : null;
        if ($gs && in_array((string) ($gs['field_name'] ?? ''), $names, true)) {
            $opts = $gs['options'] ?? ($node['advance_setting']['options'] ?? ($node['advance_setting']['choices'] ?? array()));
            if (is_string($opts)) {
                $opts = preg_split('/\r\n|\r|\n|,/', $opts);
            }
            foreach ((array) $opts as $k => $o) {
                if (is_array($o)) {
                    $val = trim((string) ($o['value'] ?? ($o['label'] ?? '')));
                    $lab = trim((string) ($o['label'] ?? $val));
                } else {
                    $val = $lab = trim((string) $o);
                    if (is_string($k) && $k !== '') {
                        $val = trim($k);
                    }
                }
                if ($val !== '') {
                    $out[$val] = $lab !== '' ? $lab : $val;
                }
            }
            return;
        }
        foreach ($node as $child) {
            $walk($child);
        }
    };
    foreach ($posts as $p) {
        $data = json_decode((string) $p->post_content, true);
        $walk($data);
        if ($out) {
            break;
        }
    }
    return $out;
}

/**
 * Rank choices (array stored value => label): the User Registration & Membership field rank_field, else the
 * older Profile Builder field, else the ranks already saved on users.
 */
function ccdf_rank_options()
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $out = ccdf_ur_rank_options();
    foreach ($out ? array() : (array) get_option('wppb_manage_fields', array()) as $f) {
        if (is_array($f) && ($f['meta-name'] ?? '') === 'rank_field') {
            $dec    = function ($s) { return trim(str_replace('%2C', ',', $s)); };
            $vals   = array_map($dec, explode(',', (string) ($f['options'] ?? '')));
            $labels = array_map($dec, explode(',', (string) ($f['labels'] ?? '')));
            foreach ($vals as $i => $v) {
                if ($v !== '') {
                    $out[$v] = (isset($labels[$i]) && $labels[$i] !== '') ? $labels[$i] : $v;
                }
            }
            break;
        }
    }
    if (!$out) {
        global $wpdb;
        $keys = ccdf_rank_meta_keys();
        $in   = implode(',', array_fill(0, count($keys), '%s'));
        foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ($in) AND meta_value <> '' ORDER BY meta_value", $keys)) as $v) {
            if (strlen($v) <= 60 && !is_serialized($v)) {
                $out[$v] = $v;
            }
        }
    }
    return $cache = (array) apply_filters('ccdf_rank_options', $out);
}

// ---------------------------------------------------------------- default logbook access by rank
/** Logbook access choices that can be a rank's default. */
function ccdf_access_levels()
{
    return array('Officer', 'Supervisor', 'Admin', 'Read-Only');
}

/** Default logbook access per rank (stored rank value => Officer | Supervisor | Admin | Read-Only). Admin Panel > Users & Roles. */
function ccdf_rank_access_defaults()
{
    $d = get_option('ccdf_rank_access', array());
    return is_array($d) ? array_filter($d, function ($v) { return in_array($v, ccdf_access_levels(), true); }) : array();
}

/** The default access for a rank value ('' = none set). Matches the stored value or its label, ignoring case. */
function ccdf_rank_default_for($rank)
{
    $rank = trim((string) $rank);
    if ($rank === '') {
        return '';
    }
    $defs = ccdf_rank_access_defaults();
    if (isset($defs[$rank])) {
        return $defs[$rank];
    }
    $opts = ccdf_rank_options();
    foreach ($defs as $k => $v) {
        $label = (string) ($opts[$k] ?? $k);
        if (strcasecmp((string) $k, $rank) === 0 || strcasecmp($label, $rank) === 0) {
            return $v;
        }
    }
    return '';
}

/**
 * Gives a user the default logbook access of their rank. Used when someone enrolls (their logbook account is
 * created), or when their rank is first saved right after enrolling; $force applies it to an existing account
 * ("Apply to existing users"). WordPress Administrators and outside-domain accounts are never changed.
 * Returns the new access when it changed, or '' when nothing changed.
 */
function ccdf_apply_rank_default($wp_user, $force = false, $source = 'enroll')
{
    global $wpdb;
    if (!($wp_user instanceof WP_User)) {
        $wp_user = get_userdata((int) $wp_user);
    }
    if (!$wp_user || !$wp_user->ID || user_can($wp_user, 'manage_options')) {
        return '';
    }
    $uid = (int) $wp_user->ID;
    if (!$force) {
        // Only for an account that just enrolled (the rank may be saved a moment after the account is created).
        $since = (int) get_user_meta($uid, 'ccdf_rank_default_pending', true);
        if (!$since) {
            return '';
        }
        if (time() - $since > 7 * DAY_IN_SECONDS) {
            delete_user_meta($uid, 'ccdf_rank_default_pending');
            return '';
        }
    }
    $email = strtolower(trim((string) $wp_user->user_email));
    if ($email === '' || !str_ends_with($email, CCDF_Settings::domain())) {
        delete_user_meta($uid, 'ccdf_rank_default_pending');
        return '';
    }
    $rank   = ccdf_user_rank($uid);
    $access = ccdf_rank_default_for($rank);
    if ($access === '') {
        if ($rank !== '' && !$force) {
            delete_user_meta($uid, 'ccdf_rank_default_pending');   // enrolled with a rank that has no default: done
        }
        return '';      // no rank yet: waits until the registration form saves it
    }
    $U   = CCDF_DB::t('users');
    $row = $wpdb->get_row($wpdb->prepare("SELECT id, role FROM `{$U}` WHERE email = %s", $email));
    if (!$row) {
        return '';
    }
    $role = $access === 'Read-Only' ? (string) $row->role : $access;
    if ($role !== $row->role) {
        $wpdb->update($U, array('role' => $role), array('id' => (int) $row->id), array('%s'), array('%d'));
    }
    $old_access = (string) get_user_meta($uid, 'ccdf_access', true) === 'read' ? 'Read-Only' : (string) $row->role;
    if ($access === 'Read-Only') {
        update_user_meta($uid, 'ccdf_access', 'read');
    } else {
        delete_user_meta($uid, 'ccdf_access');
    }
    delete_user_meta($uid, 'ccdf_rank_default_pending');
    if ($old_access !== $access) {
        ccdf_audit('rank_default_applied', 'user', (int) $row->id, array('email' => $email, 'rank' => $rank, 'old' => $old_access, 'new' => $access, 'source' => $source));
        return $access;
    }
    return '';
}

// ---------------------------------------------------------------- Civilian rank: Subscriber role, read-only access
/** Ranks that are read-only in the logbook and use the WordPress Subscriber role. Filter: ccdf_readonly_ranks. */
function ccdf_readonly_ranks()
{
    return array_map('strtolower', (array) apply_filters('ccdf_readonly_ranks', array('Civilian')));
}

function ccdf_is_civilian($user_id)
{
    $v = ccdf_user_rank($user_id);
    if ($v === '') {
        return false;
    }
    $label = (string) (ccdf_rank_options()[$v] ?? $v);
    return (bool) array_intersect(array(strtolower($v), strtolower($label)), ccdf_readonly_ranks());
}

/** "Read-Only" chosen in the Logbook access dropdown (Admin Panel > Users): 'read', otherwise ''. */
function ccdf_user_access($user_id)
{
    return (string) get_user_meta((int) $user_id, 'ccdf_access', true) === 'read' ? 'read' : '';
}

/** True when the user's WordPress role is Subscriber (and they have no other role). */
function ccdf_is_subscriber($wp_user)
{
    $roles = array_values((array) $wp_user->roles);
    return in_array('subscriber', $roles, true) && count($roles) === 1;
}

/**
 * Why the user is read-only by default (before any switch): 'domain' (email outside the allowed domain),
 * 'subscriber' (WordPress role Subscriber), 'civilian' (Civilian rank) or '' (not read-only).
 * WordPress Administrators are never read-only by default.
 */
function ccdf_read_only_reason($wp_user)
{
    if (user_can($wp_user, 'manage_options')) {
        return '';
    }
    $email = strtolower(trim((string) $wp_user->user_email));
    if ($email === '' || !str_ends_with($email, CCDF_Settings::domain())) {
        return 'domain';
    }
    if (ccdf_is_subscriber($wp_user)) {
        return 'subscriber';
    }
    if (ccdf_is_civilian($wp_user->ID)) {
        return 'civilian';
    }
    return '';
}

/** Read-only by default (before any switch): outside-domain email, Subscriber role or Civilian rank. */
function ccdf_default_read_only($wp_user)
{
    return ccdf_read_only_reason($wp_user) !== '';
}

/**
 * Read-only in the logbook = the same access as an outside-domain account (Facility Overview only):
 * "Read-Only" chosen in Logbook access, or outside-domain email, Subscriber role or Civilian rank.
 */
function ccdf_is_read_only($wp_user)
{
    return ccdf_user_access($wp_user->ID) === 'read' || ccdf_default_read_only($wp_user);
}

/**
 * A Civilian rank uses the WordPress Subscriber role. The previous role is remembered and put back when the
 * rank changes to anything else. WordPress Administrators are never changed (so no one is locked out).
 */
function ccdf_sync_civilian_role($user_id)
{
    static $busy = array();
    $user_id = (int) $user_id;
    if (!$user_id || !empty($busy[$user_id])) {
        return;
    }
    $u = get_userdata($user_id);
    if (!$u || user_can($u, 'manage_options') || (is_multisite() && is_super_admin($user_id))) {
        return;
    }
    $busy[$user_id] = true;
    $roles = array_values((array) $u->roles);
    $saved = (string) get_user_meta($user_id, 'ccdf_role_before_civilian', true);
    if (ccdf_is_civilian($user_id)) {
        if ($roles !== array('subscriber')) {
            if ($saved === '') {
                update_user_meta($user_id, 'ccdf_role_before_civilian', implode(',', $roles));
            }
            $u->set_role('subscriber');
            ccdf_audit('civilian_role', 'user', null, array('wp_user_id' => $user_id, 'email' => $u->user_email, 'from' => $roles, 'to' => array('subscriber')));
        }
    } elseif ($saved !== '') {
        if ($roles === array('subscriber') || !$roles) {
            $restore = array_values(array_filter(explode(',', $saved), function ($r) { return $r !== '' && get_role($r); }));
            if ($restore) {
                $u->set_role(array_shift($restore));
                foreach ($restore as $r) {
                    $u->add_role($r);
                }
                ccdf_audit('civilian_role_restored', 'user', null, array('wp_user_id' => $user_id, 'email' => $u->user_email, 'to' => $u->roles));
            }
        }
        delete_user_meta($user_id, 'ccdf_role_before_civilian');
    }
    unset($busy[$user_id]);
}

/**
 * Finds the user's job_title, which may live in postmeta on a profile post. Tries a post authored by
 * the user, a post whose meta holds the user's email or ID, a post titled with the user's name, and
 * finally user meta job_title.
 */
function ccdf_find_job_title($u, $display)
{
    global $wpdb;
    $pm    = $wpdb->postmeta;
    $po    = $wpdb->posts;
    $live  = "p.post_status NOT IN ('trash','auto-draft','inherit') AND p.post_type NOT IN ('revision','nav_menu_item')";
    $base  = "SELECT jt.meta_value FROM {$pm} jt JOIN {$po} p ON p.ID = jt.post_id WHERE jt.meta_key = 'job_title' AND jt.meta_value <> '' AND {$live}";
    $order = ' ORDER BY p.post_modified DESC LIMIT 1';
    $name  = trim($u->user_firstname . ' ' . $u->user_lastname);
    $names = array_values(array_filter(array_unique(array($display, $name, $u->user_login))));

    $v = $wpdb->get_var($wpdb->prepare($base . ' AND p.post_author = %d' . $order, $u->ID));
    if (!$v) {
        $v = $wpdb->get_var($wpdb->prepare(
            "SELECT jt.meta_value FROM {$pm} jt JOIN {$po} p ON p.ID = jt.post_id JOIN {$pm} lk ON lk.post_id = jt.post_id
              WHERE jt.meta_key = 'job_title' AND jt.meta_value <> '' AND {$live}
                AND ( lk.meta_value = %s OR (lk.meta_value = %s AND (lk.meta_key LIKE %s OR lk.meta_key LIKE %s OR lk.meta_key LIKE %s)) )" . $order,
            strtolower($u->user_email), (string) $u->ID,
            '%' . $wpdb->esc_like('user') . '%', '%' . $wpdb->esc_like('employee') . '%', '%' . $wpdb->esc_like('staff') . '%'
        ));
    }
    if (!$v && $names) {
        $in = implode(',', array_fill(0, count($names), '%s'));
        $v  = $wpdb->get_var($wpdb->prepare($base . " AND p.post_title IN ({$in})" . $order, $names));
    }
    if (!$v) {
        $v = get_user_meta($u->ID, 'job_title', true);
    }
    return sanitize_text_field((string) $v);
}

/** array(display_name, first_initial, last_name) for a WP_User. */
function ccdf_identity($wp)
{
    $first = trim((string) $wp->user_firstname);
    $last  = trim((string) $wp->user_lastname);
    $display = ($first !== '' && $last !== '')
        ? mb_strtoupper(mb_substr($first, 0, 1)) . '. ' . $last
        : ($wp->display_name ?: $wp->user_login);
    $initial = mb_strtoupper(mb_substr($first !== '' ? $first : $wp->user_login, 0, 1));
    return array(mb_substr($display, 0, 120), $initial, mb_substr($last !== '' ? $last : 'User', 0, 100));
}

/** "Rank F. Last" for the WordPress user (rank_field label, else job_title lookup). */
function ccdf_formal_name($wp_user, $display)
{
    $rank_val  = ccdf_user_rank($wp_user->ID);
    $rank_opts = ccdf_rank_options();
    $title     = $rank_val !== '' ? (string) ($rank_opts[$rank_val] ?? $rank_val) : ccdf_find_job_title($wp_user, (string) $display);
    $fn = trim((string) $wp_user->user_firstname);
    $ln = trim((string) $wp_user->user_lastname);
    if ($ln === '' || $fn === '') {
        $parts = preg_split('/\s+/', trim((string) $display));
        if ($fn === '' && count($parts) > 1) {
            $fn = $parts[0];
        }
        if ($ln === '') {
            $ln = end($parts);
        }
    }
    $short = ($fn !== '' ? mb_strtoupper(mb_substr($fn, 0, 1)) . '. ' : '') . $ln;
    return trim($title . ' ' . $short);
}

function ccdf_csv_safe($v)
{
    $s = (string) $v;
    return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
}

/** START OF SHIFT header entries render as a small shaded table; returns HTML or null. */
function ccdf_sos_html($details)
{
    $labels = array('Date', 'Card', 'Shift Supervisor(s)', 'Asst. Shift Supervisor(s)', 'Floor Officer(s)', 'Tower Officer');
    $old    = array(2 => array('Shift Supervisor', 'S/S'), 3 => array('Asst. Shift Supervisor', 'A/S'), 4 => array('Floor Officer'));
    $lines  = explode("\n", (string) $details);
    if (($lines[0] ?? '') !== 'START OF SHIFT HEADER' || count($lines) < 7) {
        return null;
    }
    $html = '<table class="sos-table"><tr><th class="sos-title" colspan="2">START OF SHIFT HEADER</th></tr>';
    foreach ($labels as $i => $label) {
        $pre = $label . ':';
        if (strpos($lines[$i + 1], $pre) !== 0) {
            foreach ($old[$i] ?? array() as $o) {
                if (strpos($lines[$i + 1], $o . ':') === 0) {
                    $pre = $o . ':';
                    break;
                }
            }
        }
        if (strpos($lines[$i + 1], $pre) !== 0) {
            return null;
        }
        $html .= '<tr><td class="sos-label">' . esc_html($label) . '</td><td class="sos-val">' . esc_html(trim(substr($lines[$i + 1], strlen($pre)))) . '</td></tr>';
    }
    $html .= '</table>';
    $rest = implode("\n", array_slice($lines, 7));
    if ($rest !== '') {
        $html .= '<div class="ccdf-pre">' . esc_html($rest) . '</div>';
    }
    return $html;
}

/** COUNT entries ("1430 COUNT" + unit counts) render as the same shaded table; returns HTML or null. */
function ccdf_count_html($details)
{
    $lines = explode("\n", (string) $details);
    if (count($lines) < 3 || !preg_match('/^(\d{4}) COUNT$/', $lines[0], $m)
        || strpos($lines[1], 'Count Started at:') !== 0 || strpos($lines[2], 'Count Ended at:') !== 0) {
        return null;
    }
    $rows = array(array('Count Started at', trim(substr($lines[1], 17))), array('Count Ended at', trim(substr($lines[2], 15))));
    $i = 3;
    for (; $i < count($lines); $i++) {
        if (!preg_match('/^([A-Z0-9]{1,4}): (\d+)$/', $lines[$i], $u)) {
            break;
        }
        $rows[] = array($u[1], $u[2]);
    }
    $html = '<table class="sos-table"><tr><th class="sos-title" colspan="2">' . esc_html($m[1] . ' COUNT') . '</th></tr>';
    foreach ($rows as $r) {
        $html .= '<tr><td class="sos-label">' . esc_html($r[0]) . '</td><td class="sos-val">' . esc_html($r[1]) . '</td></tr>';
    }
    $html .= '</table>';
    $rest = implode("\n", array_slice($lines, $i));
    if ($rest !== '') {
        $html .= '<div class="ccdf-pre">' . esc_html($rest) . '</div>';
    }
    return $html;
}

/**
 * Titles of log blocks written by add-on modules (filter ccdf_log_block_titles), e.g. "BOOKING INTAKE ADDED".
 * An entry whose first line is one of these titles, followed by "Label: value" lines, shows as a table.
 */
function ccdf_log_block_titles()
{
    return array_values(array_filter(array_map('strval', (array) apply_filters('ccdf_log_block_titles', array()))));
}

/**
 * Header color of add-on log blocks (filter ccdf_log_block_styles): title => 'red' | 'yellow'.
 * Any other block header is the normal gray.
 */
function ccdf_log_block_styles()
{
    $out = array();
    foreach ((array) apply_filters('ccdf_log_block_styles', array()) as $title => $style) {
        if (in_array($style, array('red', 'yellow'), true)) {
            $out[(string) $title] = $style;
        }
    }
    return $out;
}

/** Add-on log block as a shaded table; returns HTML or null. */
function ccdf_block_html($details)
{
    $lines = explode("\n", str_replace("\r", '', (string) $details));
    if (!in_array($lines[0] ?? '', ccdf_log_block_titles(), true)) {
        return null;
    }
    $rows = array();
    $i    = 1;
    for (; $i < count($lines); $i++) {
        if (!preg_match('/^([^:\n]{1,40}): (.*)$/', $lines[$i], $m)) {
            break;
        }
        $rows[] = array($m[1], trim($m[2]));
    }
    if (!$rows) {
        return null;
    }
    $style = ccdf_log_block_styles()[$lines[0]] ?? '';
    $html  = '<table class="sos-table addon-table"><tr><th class="sos-title addon-title' . ($style ? ' hdr-' . $style : '') . '" colspan="2">' . esc_html($lines[0]) . '</th></tr>';
    foreach ($rows as $r) {
        $html .= '<tr><td class="sos-label">' . esc_html($r[0]) . '</td><td class="sos-val">' . esc_html($r[1]) . '</td></tr>';
    }
    $html .= '</table>';
    $rest = implode("\n", array_slice($lines, $i));
    if ($rest !== '') {
        $html .= '<div class="ccdf-pre">' . esc_html($rest) . '</div>';
    }
    return $html;
}

/** Escaped HTML for a log entry's details cell (SOS/COUNT tables, late entry and PREA in red, void note). */
function ccdf_details_html($r)
{
    $details = (string) $r->details;
    $voided  = (int) $r->is_voided === 1;
    $late    = ($r->category === CCDF_LATE_CATEGORY) || stripos($details, '***Late Entry') === 0;
    $cls     = trim(($voided ? 'struck ' : '') . ($late ? 'red-text' : ''));
    $out     = '<span' . ($cls ? ' class="' . esc_attr($cls) . '"' : '') . '>';
    $table   = ccdf_sos_html($details);
    if ($table === null) {
        $table = ccdf_count_html($details);
    }
    if ($table === null) {
        $table = ccdf_rhu_html($details);
    }
    if ($table === null) {
        $table = ccdf_block_html($details);
    }
    if ($table !== null) {
        $out .= $table;
    } elseif (!$late && preg_match('/^(\*\*\*PREA Rounds conducted(?: by [^*\n]*)?\*\*\*)(.*)$/is', $details, $pm)) {
        $out .= '<span class="red-text">' . esc_html($pm[1]) . '</span>' . esc_html($pm[2]);
    } else {
        $out .= esc_html($details);
    }
    $out .= '</span>';
    if (!empty($r->offline_sent_at)) {
        $out .= '<div class="offline-note">Saved on the device while offline; received ' . esc_html(mysql2date('m/d/Y Hi', $r->offline_sent_at)) . '</div>';
    }
    if ($voided) {
        $out .= '<div class="void-note">VOIDED by ' . esc_html($r->voided_by_name ?: 'administrator') . ' on '
            . esc_html(ccdf_local_time($r->voided_at)) . ': ' . esc_html((string) $r->void_reason) . '</div>';
    }
    return $out;
}

/**
 * Standard SELECT for log rows used by the officer app (REST). Returns rows with a resolved
 * "shift" name. The shift name is resolved in PHP (not with COALESCE in SQL) so it never trips over
 * the mixed collations the original tables have.
 */
function ccdf_log_select_sql($from = null)
{
    $L = $from === null ? '`' . CCDF_DB::t('unit_logs') . '`' : ccdf_logs_source($from);   // with a date: archived years too
    $S = CCDF_DB::t('shift_cards');
    $U = CCDF_DB::t('users');
    return "SELECT l.id, l.log_date, s.name AS shift_card_name, l.shift AS shift_snapshot, l.shift_id, l.unit,
                   l.entry_time, l.category, l.details, l.created_at, u.display_name,
                   l.is_voided, l.void_reason, l.voided_at, vu.display_name AS voided_by_name, l.offline_sent_at, l.user_id
              FROM {$L} l
              LEFT JOIN `{$S}` s ON s.id = l.shift_id
              LEFT JOIN `{$U}` u ON u.id = l.user_id
              LEFT JOIN `{$U}` vu ON vu.id = l.voided_by";
}

/** Normalise log rows for JSON output (adds "shift", drops helper columns). */
function ccdf_shape_log_rows($rows)
{
    $out   = array();
    $files = class_exists('CCDF_Attachments') ? CCDF_Attachments::for_logs(wp_list_pluck((array) $rows, 'id')) : array();
    $ctx   = CCDF_Auth::ctx();
    $sup   = !empty($ctx['is_supervisor']);
    foreach ((array) $rows as $r) {
        $out[] = array(
            'id'             => (int) $r->id,
            'log_date'       => $r->log_date,
            'shift'          => ($r->shift_card_name !== null && $r->shift_card_name !== '') ? $r->shift_card_name : $r->shift_snapshot,
            'shift_id'       => (int) $r->shift_id,
            'unit'           => $r->unit,
            'entry_time'     => $r->entry_time,
            'category'       => $r->category,
            'details'        => $r->details,
            'created_at'     => $r->created_at,
            'display_name'   => $r->display_name,
            'is_voided'      => (int) $r->is_voided,
            'void_reason'    => $r->void_reason,
            'voided_at'      => $r->voided_at,
            'voided_by_name' => $r->voided_by_name,
            'offline_sent'   => !empty($r->offline_sent_at) ? mysql2date('m/d/Y Hi', $r->offline_sent_at) : '',
            'files'          => $files[(int) $r->id] ?? array(),
            // May attach a file now: the author within an hour of saving, or a supervisor (not voided or archived entries).
            'can_attach'     => class_exists('CCDF_Attachments') && empty($r->archived) && (int) $r->is_voided === 0
                && CCDF_Attachments::allowed_on($r->unit)
                && count($files[(int) $r->id] ?? array()) < CCDF_Attachments::MAX_FILES
                && ($sup || ((int) ($r->user_id ?? 0) === (int) $ctx['id'] && time() - (int) strtotime(get_gmt_from_date((string) $r->created_at)) <= CCDF_Attachments::EDIT_WINDOW)),
        );
    }
    return $out;
}

/**
 * Shortcode output must survive the_content filters. Themes and builders (Elementor, Astra, ...)
 * can run wpautop over it, which turns line breaks into <p>/<br> tags and wrecks the layout
 * (e.g. the top buttons stacking). Collapse whitespace between tags and encode any line break
 * that is real content (log details, audit JSON) as &#10;, so nothing is left for wpautop.
 */
function ccdf_compact_html($html)
{
    $html = preg_replace('/>\s+</', '> <', (string) $html);
    $html = str_replace(array("\r\n", "\r", "\n"), '&#10;', trim($html));
    return $html;
}

// ---------------------------------------------------------------- RHU placement entry
/** Labels of the RHU ENTRY block, in stored order. */
function ccdf_rhu_labels()
{
    return array('Inmate Name', 'Booking #', 'Cell #', 'Date of Placement', 'Time of Placement', 'Admission Type',
        'Reason for Admission', 'Supervisor Housing Inmate', 'Tentative Release Date', 'Special Medical or Psychiatric Needs');
}

/** Layout used by RHU entries saved before "Admission Type" was added (still displayed as a table). */
function ccdf_rhu_labels_v1()
{
    return array('Inmate Name', 'Booking #', 'Cell #', 'Date of Placement', 'Time of Placement', 'Reason for Admission',
        'Supervisor Housing Inmate', 'Tentative Release Date', 'Special Medical or Psychiatric Needs');
}

/** Reason-for-admission check boxes. */
function ccdf_rhu_reasons()
{
    return array('PH', 'PC', 'AC', 'DC', 'Other');
}

/**
 * RHU cell list (Admin Panel > RHU Roster > Cells), top to bottom:
 * array of array('name', 'color' ('' or #rrggbb), 'active' (0/1, "Show"), 'default' (0/1), 'temp' (0/1, "Temporary")).
 * An empty list keeps Cell # as a free-text box.
 */
function ccdf_rhu_cells($shown_only = false)
{
    $out = array();
    $def = false;
    foreach ((array) get_option('ccdf_rhu_cells', array()) as $c) {
        if (!is_array($c) || !isset($c['name']) || trim((string) $c['name']) === '') {
            continue;
        }
        $row = array(
            'name'    => mb_substr(trim((string) $c['name']), 0, 50),
            'color'   => preg_match('/^#[0-9a-f]{6}$/i', (string) ($c['color'] ?? '')) ? strtolower($c['color']) : '',
            'active'  => !empty($c['active']) ? 1 : 0,
            'default' => !$def && !empty($c['default']) && !empty($c['active']) ? 1 : 0,
            'temp'    => !empty($c['temp']) ? 1 : 0,   // a temporary location (e.g. a shower): moves there need no typed reason
        );
        $def = $def || $row['default'];
        if ($shown_only && !$row['active']) {
            continue;
        }
        $out[] = $row;
    }
    return $out;
}

/** Name of the listed RHU cell matching $v (any case, shown or hidden), or '' if not in the list. */
function ccdf_rhu_cell_match($v)
{
    $v = strtolower(trim((string) $v));
    foreach (ccdf_rhu_cells() as $c) {
        if (strtolower($c['name']) === $v) {
            return $c['name'];
        }
    }
    return '';
}

/** True if $name is a listed RHU cell marked Temporary (e.g. a shower). */
function ccdf_rhu_cell_is_temp($name)
{
    $v = strtolower(trim((string) $name));
    foreach (ccdf_rhu_cells() as $c) {
        if (strtolower($c['name']) === $v) {
            return (bool) $c['temp'];
        }
    }
    return false;
}

/** Most RHU cells that can be marked Temporary. */
define('CCDF_RHU_MAX_TEMP', 4);

/** The post this user chose on the Shift Log setup screen ('' if none within the last 16 hours). */
function ccdf_active_post($uid = 0)
{
    $uid = $uid ? (int) $uid : get_current_user_id();
    if (!$uid) {
        return '';
    }
    $at = (int) get_user_meta($uid, 'ccdf_active_post_at', true);
    if (!$at || time() - $at > 16 * HOUR_IN_SECONDS) {
        return '';
    }
    return (string) get_user_meta($uid, 'ccdf_active_post', true);
}

function ccdf_set_active_post($uid, $unit, $shift_id = 0)
{
    update_user_meta((int) $uid, 'ccdf_active_post', (string) $unit);
    update_user_meta((int) $uid, 'ccdf_active_shift_id', max(0, (int) $shift_id));
    update_user_meta((int) $uid, 'ccdf_active_post_at', time());
}

/**
 * The shift card to put on a log entry written for this user by an add-on (object with id and name, or null).
 * 1) The shift card the user chose on the Shift Log setup screen (last 16 hours).
 * 2) Otherwise the card whose hours cover the facility time now. Cards with the same hours (e.g. A and C, B and D)
 *    are told apart by the most recent log entry written on one of them.
 */
function ccdf_shift_card_for_user($uid = 0)
{
    global $wpdb;
    $uid   = $uid ? (int) $uid : get_current_user_id();
    $table = CCDF_DB::t('shift_cards');
    if ($uid && ccdf_active_post($uid) !== '') {
        $sid = (int) get_user_meta($uid, 'ccdf_active_shift_id', true);
        if ($sid) {
            $row = $wpdb->get_row($wpdb->prepare('SELECT id, name, start_time, end_time FROM `' . $table . '` WHERE id = %d AND is_active = 1', $sid));
            if ($row) {
                return $row;
            }
        }
    }
    $cards = (array) $wpdb->get_results('SELECT id, name, start_time, end_time FROM `' . $table . '` WHERE is_active = 1 ORDER BY sort_order ASC, id ASC');
    $now   = wp_date('H:i:s');
    $match = array();
    foreach ($cards as $c) {
        $s = (string) $c->start_time;
        $e = (string) $c->end_time;
        if ($s !== $e && ($s < $e ? ($now >= $s && $now < $e) : ($now >= $s || $now < $e))) {
            $match[(int) $c->id] = $c;
        }
    }
    $lid = ($uid && $uid === get_current_user_id()) ? (int) (CCDF_Auth::ctx()['id'] ?? 0) : 0;
    if (count($match) > 1 && $lid) {
        // Cards with the same hours: the card on this user's own most recent entry (last 14 hours).
        $ids  = implode(',', array_map('intval', array_keys($match)));
        $mine = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT shift_id FROM `' . CCDF_DB::t('unit_logs') . "` WHERE user_id = %d AND shift_id IN ($ids) AND is_voided = 0
               AND created_at >= NOW() - INTERVAL 14 HOUR ORDER BY id DESC LIMIT 1",
            $lid
        ));
        if ($mine && isset($match[$mine])) {
            return $match[$mine];
        }
    }
    if (count($match) > 1) {
        $ids    = implode(',', array_map('intval', array_keys($match)));
        $recent = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT shift_id FROM `' . CCDF_DB::t('unit_logs') . "` WHERE shift_id IN ($ids) AND is_voided = 0 AND log_date >= %s ORDER BY id DESC LIMIT 1",
            wp_date('Y-m-d', time() - DAY_IN_SECONDS)
        ));
        if ($recent && isset($match[$recent])) {
            return $match[$recent];
        }
    }
    if ($match) {
        return reset($match);
    }
    return $cards ? $cards[0] : null;
}

/**
 * One-time repair for add-on log entries saved on the wrong one of two shift cards with the same hours
 * (e.g. A-Card instead of C-Card). Each entry takes the card on the same officer's nearest other log entry
 * (within 8 hours), and only when that card has exactly the same hours. Returns how many entries changed.
 */
function ccdf_fix_twin_shift_cards($category, $title_prefixes = array())
{
    global $wpdb;
    $L     = CCDF_DB::t('unit_logs');
    $cards = array();
    foreach ((array) $wpdb->get_results('SELECT id, name, start_time, end_time FROM `' . CCDF_DB::t('shift_cards') . '`') as $c) {
        $cards[(int) $c->id] = $c;
    }
    $sql    = "SELECT id, user_id, shift_id, created_at FROM `{$L}` WHERE category = %s";
    $params = array($category);
    $likes  = array();
    foreach ((array) $title_prefixes as $t) {
        $likes[]  = 'details LIKE %s';
        $params[] = $wpdb->esc_like($t) . '%';
    }
    if ($likes) {
        $sql .= ' AND (' . implode(' OR ', $likes) . ')';
    }
    $fixed = 0;
    foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $params)) as $r) {
        $cur = $cards[(int) $r->shift_id] ?? null;
        if (!$cur) {
            continue;
        }
        $nid = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT shift_id FROM `{$L}` WHERE user_id = %d AND category <> %s AND is_voided = 0
               AND created_at BETWEEN %s - INTERVAL 8 HOUR AND %s + INTERVAL 8 HOUR
             ORDER BY ABS(TIMESTAMPDIFF(SECOND, created_at, %s)) ASC LIMIT 1",
            (int) $r->user_id, $category, $r->created_at, $r->created_at, $r->created_at
        ));
        $new = $cards[$nid] ?? null;
        if (!$new || $nid === (int) $r->shift_id || $new->start_time !== $cur->start_time || $new->end_time !== $cur->end_time) {
            continue;
        }
        if ($wpdb->update($L, array('shift_id' => $nid, 'shift' => $new->name), array('id' => (int) $r->id), array('%d', '%s'), array('%d'))) {
            $fixed++;
        }
    }
    return $fixed;
}

/**
 * May the current user change the logbook's settings? Site administrators and logbook Admins
 * (WordPress role Super User) have every section of the Admin Panel.
 */
function ccdf_can_settings()
{
    if (current_user_can('manage_options')) {
        return true;
    }
    $c = CCDF_Auth::ctx();
    return !empty($c['can_panel']);
}

/** Is the current user working one of these posts? WordPress Administrators always pass. */
function ccdf_user_on_posts($posts)
{
    if (current_user_can('manage_options')) {
        return true;
    }
    $cur = ccdf_active_post();
    return $cur !== '' && in_array($cur, array_map('strval', (array) $posts), true);
}

/** Does this post use the RHU ENTRY form? (filter: ccdf_is_rhu_post) */
function ccdf_is_rhu_post($unit)
{
    return (bool) apply_filters('ccdf_is_rhu_post', (bool) preg_match('/^\s*rhu\s*$/i', (string) $unit), $unit);
}

/** Labels of the RHU RELEASE block, in stored order. */
function ccdf_rhu_release_labels()
{
    return array('Inmate Name', 'Booking #', 'Cell #', 'Admission Type', 'Reason for Admission', 'Date of Placement', 'Date of Release', 'Time of Release', 'Released To', 'Authorized By');
}

/** RHU RELEASE with the Reason for Release (RHU Roster add-on 2.4+). */
function ccdf_rhu_release_labels_v3()
{
    return array_merge(ccdf_rhu_release_labels(), array('Reason for Release'));
}

/** RHU RELEASE layout written before Admission Type / Reason for Admission were added (still shown as a table). */
function ccdf_rhu_release_labels_v1()
{
    return array('Inmate Name', 'Booking #', 'Cell #', 'Date of Placement', 'Date of Release', 'Time of Release', 'Released To', 'Authorized By');
}

/**
 * Splits an RHU ENTRY / RHU RELEASE entry into its fields.
 * Returns array('title' => 'RHU ENTRY'|'RHU RELEASE', 'fields' => label => value, 'rest' => remarks) or null.
 */
function ccdf_rhu_parse($details)
{
    $lines = explode("\n", str_replace("\r", '', (string) $details));
    $title = $lines[0] ?? '';
    if ($title === 'RHU ENTRY') {
        $sets = array(ccdf_rhu_labels(), ccdf_rhu_labels_v1());
    } elseif ($title === 'RHU RELEASE') {
        $sets = array(ccdf_rhu_release_labels_v3(), ccdf_rhu_release_labels(), ccdf_rhu_release_labels_v1());
    } elseif ($title === 'RHU ROSTER UPDATE') {
        // Written by the RHU Roster add-on: "Label: value" lines, any labels.
        $fields = array();
        $i      = 1;
        for (; $i < count($lines); $i++) {
            if (!preg_match('/^([^:\n]{1,40}): (.*)$/', $lines[$i], $m)) {
                break;
            }
            $fields[$m[1]] = trim($m[2]);
        }
        return $fields ? array('title' => $title, 'fields' => $fields, 'rest' => implode("\n", array_slice($lines, $i))) : null;
    } else {
        return null;
    }
    foreach ($sets as $labels) {
        if (count($lines) < count($labels) + 1) {
            continue;
        }
        $fields = array();
        foreach ($labels as $i => $label) {
            if (strpos($lines[$i + 1], $label . ':') !== 0) {
                $fields = null;
                break;
            }
            $fields[$label] = trim(substr($lines[$i + 1], strlen($label) + 1));
        }
        if ($fields !== null) {
            return array('title' => $title, 'fields' => $fields, 'rest' => implode("\n", array_slice($lines, count($labels) + 1)));
        }
    }
    return null;
}

/** RHU ENTRY / RHU RELEASE entries render as a shaded table; returns HTML or null. */
function ccdf_rhu_html($details)
{
    $p = ccdf_rhu_parse($details);
    if (!$p) {
        return null;
    }
    $cls  = $p['title'] === 'RHU RELEASE' ? 'rhu-release-title' : ($p['title'] === 'RHU ROSTER UPDATE' ? 'rhu-update-title' : 'rhu-title');
    $html = '<table class="sos-table rhu-table"><tr><th class="sos-title ' . $cls . '" colspan="2">' . esc_html($p['title']) . '</th></tr>';
    foreach ($p['fields'] as $label => $val) {
        $html .= '<tr><td class="sos-label">' . esc_html($label) . '</td><td class="sos-val">' . esc_html($val) . '</td></tr>';
    }
    $html .= '</table>';
    if ($p['rest'] !== '') {
        $html .= '<div class="ccdf-pre">' . esc_html($p['rest']) . '</div>';
    }
    return $html;
}

// ---------------------------------------------------------------- log categories
/** Categories the app depends on: they always exist and cannot be renamed, deactivated or deleted. */
function ccdf_required_categories()
{
    return array(CCDF_DEFAULT_CATEGORY, CCDF_LATE_CATEGORY, CCDF_PREA_CATEGORY, CCDF_RHU_CATEGORY);
}

/** Why a category is locked ('' when it is not). */
function ccdf_category_lock_reason($name)
{
    if ($name === CCDF_DEFAULT_CATEGORY) {
        return 'the default category for every entry';
    }
    if ($name === CCDF_LATE_CATEGORY) {
        return 'used by the LATE ENTRY button';
    }
    if ($name === CCDF_RHU_CATEGORY) {
        return 'used by the RHU ENTRY button';
    }
    if (preg_match(CCDF_PREA_REGEX, (string) $name)) {
        return 'used by the PREA Rounds button';
    }
    return '';
}

/** Categories set only by their special buttons, never picked from the dropdown. */
function ccdf_is_button_only_category($name)
{
    return $name === CCDF_LATE_CATEGORY || $name === CCDF_RHU_CATEGORY || preg_match(CCDF_PREA_REGEX, (string) $name);
}

// ---------------------------------------------------------------- quick actions per post
/** Post IDs a quick action is limited to (empty array = every post). */
function ccdf_qa_post_ids($csv)
{
    return array_values(array_filter(array_map('intval', explode(',', (string) $csv))));
}

/** Is the quick action (row with post_ids) available on this post? */
function ccdf_qa_available_on($qa, $unit)
{
    $ids = ccdf_qa_post_ids($qa->post_ids ?? '');
    if (!$ids) {
        return true;
    }
    global $wpdb;
    static $id_by_name = null;
    if ($id_by_name === null) {
        $id_by_name = array();
        foreach ((array) $wpdb->get_results('SELECT id, unit_name FROM `' . CCDF_DB::t('post') . '`') as $p) {
            $id_by_name[mb_strtolower($p->unit_name)] = (int) $p->id;
        }
    }
    $pid = $id_by_name[mb_strtolower((string) $unit)] ?? 0;
    return $pid && in_array($pid, $ids, true);
}

// ---------------------------------------------------------------- quick-action button colors
/** Preset swatches offered in the Admin Panel (any other #rrggbb can be picked too). */
function ccdf_qa_color_presets()
{
    return array(
        '#dc2626' => 'Red', '#ea580c' => 'Orange', '#d97706' => 'Amber', '#ca8a04' => 'Yellow',
        '#16a34a' => 'Green', '#0d9488' => 'Teal', '#0891b2' => 'Cyan', '#2563eb' => 'Blue',
        '#4f46e5' => 'Indigo', '#7c3aed' => 'Purple', '#db2777' => 'Pink', '#475569' => 'Slate', '#111827' => 'Black',
    );
}

/** '#rrggbb' (lower-case) or '' for the default button style. */
function ccdf_sanitize_color($v)
{
    $v = strtolower(trim((string) $v));
    return preg_match('/^#[0-9a-f]{6}$/', $v) ? $v : '';
}

/** Black or white text, whichever reads better on the given background. */
function ccdf_contrast_text($hex)
{
    $hex = ccdf_sanitize_color($hex);
    if ($hex === '') {
        return '';
    }
    $c = array();
    foreach (array(1, 3, 5) as $i) {
        $v   = hexdec(substr($hex, $i, 2)) / 255;
        $c[] = $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
    }
    $lum = 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    return $lum > 0.179 ? '#111827' : '#ffffff';
}

/** Inline style for a colored quick-action button ('' = default style). */
function ccdf_qa_style($hex)
{
    $hex = ccdf_sanitize_color($hex);
    return $hex === '' ? '' : '--qa-bg:' . $hex . ';--qa-fg:' . ccdf_contrast_text($hex) . ';';
}

// ---------------------------------------------------------------- archive of old years
/** Years moved to the archive table (Admin Panel > Backups > Archive old years). */
function ccdf_archive_years()
{
    $y = array_values(array_unique(array_map('intval', (array) get_option('ccdf_archive_years', array()))));
    sort($y);
    return $y;
}

/**
 * Table expression for reading log entries dated $from or later ('' = any date): the log alone, or the log
 * together with the archive (archived rows carry archived = 1) when the archive may hold matching years.
 * RHU entries are never archived, so the RHU Roster always reads the log alone.
 */
function ccdf_logs_source($from = '')
{
    $L     = CCDF_DB::t('unit_logs');
    $years = ccdf_archive_years();
    if (!$years || ($from !== '' && (int) substr((string) $from, 0, 4) > max($years)) || !CCDF_DB::table_exists(CCDF_DB::t('unit_logs_archive'))) {
        return "`{$L}`";
    }
    $A = CCDF_DB::t('unit_logs_archive');
    return "(SELECT l0.*, 0 AS archived FROM `{$L}` l0 UNION ALL SELECT a0.*, 1 AS archived FROM `{$A}` a0)";
}

/** Entries per year still in the daily log, and in the archive: array(year => count). */
function ccdf_log_year_counts($archive = false)
{
    global $wpdb;
    $t = CCDF_DB::t($archive ? 'unit_logs_archive' : 'unit_logs');
    if ($archive && !CCDF_DB::table_exists($t)) {
        return array();
    }
    $out = array();
    foreach ((array) $wpdb->get_results("SELECT YEAR(log_date) AS y, COUNT(*) AS n FROM `{$t}` GROUP BY YEAR(log_date) ORDER BY y DESC") as $r) {
        $out[(int) $r->y] = (int) $r->n;
    }
    return $out;
}

/**
 * Moves one year of log entries into the archive ($back = false) or back into the daily log ($back = true),
 * in batches, each batch copied and removed together. RHU entries stay in the daily log. Returns the number
 * moved, or WP_Error. Archived entries stay searchable in Log Search and the Facility Overview (read only).
 */
function ccdf_archive_move_year($year, $back = false)
{
    global $wpdb;
    $year = (int) $year;
    if ($year < 1990 || $year >= (int) wp_date('Y')) {
        return new WP_Error('ccdf_archive', 'Only years before this year can be archived.');
    }
    $L    = CCDF_DB::t('unit_logs');
    $A    = CCDF_DB::t('unit_logs_archive');
    if (!CCDF_DB::table_exists($A)) {
        return new WP_Error('ccdf_archive', 'The archive table is missing. Deactivate and activate the plugin, then try again.');
    }
    $src  = $back ? $A : $L;
    $dst  = $back ? $L : $A;
    $cond = $wpdb->prepare('log_date BETWEEN %s AND %s', $year . '-01-01', $year . '-12-31') . ($back ? '' : $wpdb->prepare(' AND category <> %s', CCDF_RHU_CATEGORY));
    $moved = 0;
    @set_time_limit(300);
    while (true) {
        $ids = array_map('intval', (array) $wpdb->get_col("SELECT id FROM `{$src}` WHERE {$cond} ORDER BY id LIMIT 2000"));
        if (!$ids) {
            break;
        }
        $in = implode(',', $ids);
        $wpdb->query('START TRANSACTION');
        $a = $wpdb->query("INSERT INTO `{$dst}` SELECT * FROM `{$src}` WHERE id IN ({$in})");
        $b = $a === false ? false : $wpdb->query("DELETE FROM `{$src}` WHERE id IN ({$in})");
        if ($a === false || $b === false) {
            $err = $wpdb->last_error;
            $wpdb->query('ROLLBACK');
            return new WP_Error('ccdf_archive', 'Stopped after ' . $moved . ' entries: ' . $err);
        }
        $wpdb->query('COMMIT');
        $moved += count($ids);
    }
    $years = ccdf_archive_years();
    if ($back) {
        $years = array_values(array_diff($years, array($year)));
    } elseif (!in_array($year, $years, true)) {
        $years[] = $year;
    }
    update_option('ccdf_archive_years', $years, false);
    return $moved;
}

/** Links (and small pictures) for a log entry's attachments; '' when it has none. */
function ccdf_attachments_html($files)
{
    if (!$files) {
        return '';
    }
    $h = '<div class="att-list">';
    foreach ($files as $f) {
        $h .= '<a class="att-item" href="' . esc_url($f['url']) . '" target="_blank" rel="noopener" title="' . esc_attr($f['name'] . ' (' . $f['size'] . ')') . '">'
            . ($f['image'] ? '<img class="att-thumb no-print" src="' . esc_url($f['url']) . '" alt="" loading="lazy">' : '<span class="att-icon no-print" aria-hidden="true">PDF</span>')
            . '<span class="att-name">📎 ' . esc_html($f['name']) . '</span></a>';
    }
    return $h . '</div>';
}

/** The "TEST COPY" bar shown on every logbook page of the staging site ('' on the live site). */
function ccdf_staging_banner()
{
    if (!class_exists('CCDF_Settings') || !CCDF_Settings::is_staging()) {
        return '';
    }
    return '<div class="ccdf-staging-bar" role="note">🧪 STAGING &mdash; TEST COPY. Entries made here are NOT part of the official logbook. Use it only to try updates.</div>';
}

