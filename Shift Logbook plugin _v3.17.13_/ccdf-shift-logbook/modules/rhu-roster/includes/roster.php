<?php
/**
 * The RHU Roster is read only from the shift log (the logbook's unit_logs table, RHU category):
 *   RHU ENTRY          adds an inmate (keyed by booking #)
 *   RHU ROSTER UPDATE  changes fields of that inmate's record (written by this add-on)
 *   RHU RELEASE        removes the inmate
 * Voided entries are ignored, so voiding in Log Search undoes them. The add-on keeps no table of
 * its own; its only settings are the roster page and the printed signature lines.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Labels written in RHU ROSTER UPDATE entries for each editable field. */
function ccdf_rr_update_labels()
{
    return array(
        'name'      => 'Inmate Name',
        'cell'      => 'Cell #',
        'type'      => 'Admission Type',
        'reason'    => 'Reason for Admission',
        'recommend' => 'Recommendation for Review',
        'release'   => 'EOS Date',          // one date: the RHU ENTRY's Tentative Release Date, TBD or a date
        'needs'     => 'Special Medical or Psychiatric Needs',
        'home'      => 'Home Cell',         // the cell kept for an inmate while in a Temporary location (e.g. a shower)
    );
}

/**
 * Cells held on the roster: lowercase cell name => array('cell', 'key', 'name', 'booking').
 * Both an inmate's current cell and, while they are in a Temporary location, their Home Cell are held.
 * $except_key leaves one inmate's own cells out (when editing that inmate).
 */
function ccdf_rr_occupied($except_key = '', $roster = null)
{
    $out = array();
    foreach ($roster === null ? ccdf_rr_roster() : $roster as $r) {
        if ($except_key !== '' && $r['key'] === $except_key) {
            continue;
        }
        foreach (array($r['cell'], $r['home']) as $c) {
            $c = trim((string) $c);
            if ($c !== '' && !isset($out[strtolower($c)])) {
                $out[strtolower($c)] = array('cell' => $c, 'key' => $r['key'], 'name' => $r['name'], 'booking' => $r['booking']);
            }
        }
    }
    return $out;
}

/**
 * Reason for Change choices in the roster's Edit window (Admin Panel > RHU Roster > Reasons for Change),
 * top to bottom: array of array('name', 'active'). "Other" (free text) is always offered after them.
 */
function ccdf_rr_change_reasons($shown_only = false)
{
    $saved = get_option('ccdf_rr_change_reasons', false);
    if (!is_array($saved)) {
        $saved = array_map(function ($n) { return array('name' => $n, 'active' => 1); },
            array('Cell Change', 'Status Change', 'EOS Date Change', 'Correction of Information', 'Classification Review', 'Supervisor Directive'));
    }
    $out = array();
    foreach ($saved as $r) {
        if (!is_array($r) || trim((string) ($r['name'] ?? '')) === '' || ($shown_only && empty($r['active']))) {
            continue;
        }
        $out[] = array('name' => mb_substr(trim((string) $r['name']), 0, 100), 'active' => !empty($r['active']) ? 1 : 0);
    }
    return $out;
}

/** Reasons written by the roster itself for moves into / back from a Temporary location. */
function ccdf_rr_auto_reasons()
{
    return array('temp' => 'Temporary Assignment', 'back' => 'Returned from Temporary Assignment');
}

/** Recommendation for Review choices. */
function ccdf_rr_recommend_options()
{
    return array('Release', 'Retain');
}

/** Roster key for a booking number: case, spaces and dashes do not matter. */
function ccdf_rr_key($booking)
{
    return strtoupper(preg_replace('/[\s\-]+/', '', (string) $booking));
}

/** Release date value: 'TBD' or MM/DD/YYYY; returns array(display, YYYY-MM-DD or ''). */
function ccdf_rr_release_parts($v)
{
    $v = trim((string) $v);
    if ($v === '' || strtoupper($v) === 'TBD') {
        return array('TBD', '');
    }
    $db = ccdf_mdy_to_db($v);
    return $db ? array(ccdf_fmt_date($db), $db) : array($v, '');
}

/**
 * Inmates currently in RHU, sorted by cell. Each record: key, rev (id of the last log entry applied),
 * unit, name, booking, cell, home (Home Cell while in a Temporary location, else ''), placed_date, placed_time, type (Admission Type, shown as Status), reason, supervisor,
 * recommend (Release|Retain|''), release, release_date, needs, placed_by, days,
 * release_status (tbd|ok|due|overdue), updated_by, updated_at.
 */
function ccdf_rr_roster()
{
    global $wpdb;
    $L    = CCDF_DB::t('unit_logs');
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT id, user_id, log_date, entry_time, unit, details FROM `{$L}` WHERE category = %s AND is_voided = 0 ORDER BY log_date ASC, id ASC",
        CCDF_RHU_CATEGORY
    ));
    $roster = array();
    $names  = array();
    $who    = function ($uid) use (&$names, $wpdb) {
        $uid = (int) $uid;
        if (!isset($names[$uid])) {
            $names[$uid] = (string) $wpdb->get_var($wpdb->prepare('SELECT display_name FROM `' . CCDF_DB::t('users') . '` WHERE id = %d', $uid));
        }
        return $names[$uid] !== '' ? $names[$uid] : 'System';
    };
    foreach ((array) $rows as $r) {
        $p = ccdf_rhu_parse($r->details);
        if (!$p || !isset($p['fields']['Booking #'])) {
            continue;
        }
        $f   = $p['fields'];
        $key = ccdf_rr_key($f['Booking #']);
        if ($key === '') {
            continue;
        }
        if ($p['title'] === 'RHU RELEASE') {
            unset($roster[$key]);
            continue;
        }
        if ($p['title'] === 'RHU ROSTER UPDATE') {
            if (!isset($roster[$key])) {
                continue;                       // updates for someone not on the roster are ignored
            }
            $rec = $roster[$key];
            // Updates before 2.6 wrote the release date as "Tentative Release Date"; it is the EOS Date now.
            if (isset($f['Tentative Release Date']) && !isset($f['EOS Date'])) {
                $f['EOS Date'] = $f['Tentative Release Date'];
            }
            // Earlier 2.0 entries used "Placement Type" / "Reason for Placement".
            foreach (array('Placement Type' => 'Admission Type', 'Reason for Placement' => 'Reason for Admission') as $old_l => $new_l) {
                if (isset($f[$old_l]) && !isset($f[$new_l])) {
                    $f[$new_l] = $f[$old_l];
                }
            }
            foreach (ccdf_rr_update_labels() as $k => $label) {
                if (!array_key_exists($label, $f)) {
                    continue;
                }
                if ($k === 'recommend') {
                    $rec['recommend'] = in_array($f[$label], ccdf_rr_recommend_options(), true) ? $f[$label] : '';
                } elseif ($k === 'home') {
                    $rec['home'] = strtoupper(trim($f[$label])) === 'N/A' ? '' : $f[$label];
                } elseif ($k === 'release') {
                    list($rec['release'], $rec['release_date']) = ccdf_rr_release_parts($f[$label]);
                } else {
                    $rec[$k] = $f[$label];
                }
            }
            $rec['rev']        = (int) $r->id;
            $rec['updated_by'] = $who($r->user_id);
            $rec['updated_at'] = ccdf_fmt_date($r->log_date) . ' ' . $r->entry_time;
            if (!empty($f['Corrected Booking #']) && ccdf_rr_key($f['Corrected Booking #']) !== '') {
                $new_key        = ccdf_rr_key($f['Corrected Booking #']);
                $rec['booking'] = $f['Corrected Booking #'];
                $rec['key']     = $new_key;
                unset($roster[$key]);
                $key = $new_key;
            }
            $roster[$key] = $rec;
            continue;
        }
        // RHU ENTRY: a new placement (replaces an earlier one for the same booking #).
        list($rel, $rel_db) = ccdf_rr_release_parts($f['Tentative Release Date'] ?? 'TBD');
        $roster[$key] = array(
            'key'          => $key,
            'rev'          => (int) $r->id,
            'log_id'       => (int) $r->id,
            'unit'         => $r->unit,
            'name'         => $f['Inmate Name'] ?? '',
            'booking'      => $f['Booking #'],
            'cell'         => $f['Cell #'] ?? '',
            'home'         => '',          // Home Cell while in a Temporary location
            'placed_date'  => ccdf_mdy_to_db($f['Date of Placement'] ?? '') ?: $r->log_date,
            'placed_time'  => $f['Time of Placement'] ?? '',
            // RHU ENTRY layout before "Admission Type" existed: its "Reason for Admission" line held the
            // PH/PC/AC/DC/Other check boxes, so it is the Status and there is no free-text reason.
            'type'         => isset($f['Admission Type']) ? $f['Admission Type'] : ($f['Reason for Admission'] ?? ''),
            'reason'       => isset($f['Admission Type']) ? ($f['Reason for Admission'] ?? '') : '',
            'supervisor'   => $f['Supervisor Housing Inmate'] ?? '',
            'recommend'    => '',          // Recommendation for Review: Release / Retain
            'release'      => $rel,
            'release_date' => $rel_db,
            'needs'        => $f['Special Medical or Psychiatric Needs'] ?? '',
            'placed_by'    => $who($r->user_id),
            'updated_by'   => '',
            'updated_at'   => '',
        );
    }
    $today = wp_date('Y-m-d');
    $out   = array();
    foreach ($roster as $item) {
        $d1 = DateTime::createFromFormat('!Y-m-d', $item['placed_date']);
        $d2 = DateTime::createFromFormat('!Y-m-d', $today);
        // Days in RHU: the day of placement counts as day 1 (facility practice).
        $item['days']   = ($d1 && $d2) ? max(0, (int) $d1->diff($d2)->format('%r%a')) + 1 : 1;
        $item['release_status'] = $item['release_date'] === '' ? 'tbd' : ($item['release_date'] < $today ? 'overdue' : ($item['release_date'] === $today ? 'due' : 'ok'));
        $out[] = $item;
    }
    // Sorted by cell: the order of the Admin Panel cell list first, then any other cell names A-Z.
    $rank = array();
    foreach (ccdf_rhu_cells() as $i => $c) {
        $rank[strtolower($c['name'])] = $i;
    }
    usort($out, function ($a, $b) use ($rank) {
        $ra = $rank[strtolower(trim($a['cell']))] ?? PHP_INT_MAX;
        $rb = $rank[strtolower(trim($b['cell']))] ?? PHP_INT_MAX;
        return ($ra <=> $rb) ?: (strnatcasecmp($a['cell'], $b['cell']) ?: strcasecmp($a['name'], $b['name']));
    });
    return $out;
}

function ccdf_rr_find($key)
{
    foreach (ccdf_rr_roster() as $item) {
        if ($item['key'] === $key) {
            return $item;
        }
    }
    return null;
}

// ---------------------------------------------------------------- people
/** Titles of the 4 signature lines at the end of the printed roster (Settings). */
function ccdf_rr_signature_labels()
{
    $def = array('RHU Officer', 'RHU Supervisor', 'Shift Supervisor', 'Chief of Security');
    $set = (array) get_option('ccdf_rr_signatures', array());
    $out = array();
    for ($i = 0; $i < 4; $i++) {
        $v     = isset($set[$i]) ? trim((string) $set[$i]) : '';
        $out[] = $v !== '' ? $v : $def[$i];
    }
    return $out;
}

/** Posts with RHU Roster access (Admin Panel > RHU Roster). Not set yet = the RHU post(s). */
function ccdf_rr_access_posts()
{
    $set = get_option('ccdf_rr_access_posts', null);
    if (is_array($set) && $set) {
        return array_values(array_map('strval', $set));
    }
    global $wpdb;
    $all = (array) $wpdb->get_col('SELECT unit_name FROM `' . CCDF_DB::t('post') . '` WHERE is_active = 1');
    return array_values(array_filter($all, 'ccdf_is_rhu_post'));
}

/** Is the user working a post with RHU Roster access? (WordPress Administrators always are.) */
function ccdf_rr_on_access_post()
{
    return function_exists('ccdf_user_on_posts') && ccdf_user_on_posts(ccdf_rr_access_posts());
}

/** Can view the roster: an active facility logbook user (not a view-only outside account) working a post with access. */
function ccdf_rr_can_view()
{
    $c = CCDF_Auth::ctx();
    return $c['status'] === 'ok' && empty($c['is_external']) && ccdf_rr_on_access_post();
}

/** Can change records and release: WordPress Administrators and logbook Supervisors / Admins. */
function ccdf_rr_is_rhu_supervisor()
{
    if (!ccdf_rr_can_view()) {
        return false;
    }
    return current_user_can('manage_options') || !empty(CCDF_Auth::ctx()['is_supervisor']);
}

/** URL of the page holding [ccdf_rhu_roster] ('' if none yet). */
function ccdf_rr_page_url()
{
    $pid = (int) get_option('ccdf_rr_page_id', 0);
    return ($pid && get_post_status($pid) === 'publish') ? get_permalink($pid) : '';
}

// ---------------------------------------------------------------- writing to the log
/** The shift card running now (facility time), or the first active card. */
function ccdf_rr_current_shift()
{
    // The shift card the officer chose on the Shift Log setup screen (see ccdf_shift_card_for_user in the core plugin).
    return ccdf_shift_card_for_user();
}

/** Adds an RHU-category entry to the shift log for the record's post. Returns the new id or WP_Error. */
function ccdf_rr_write_log($unit, $block)
{
    global $wpdb;
    $shift = ccdf_rr_current_shift();
    if (!$shift) {
        return new WP_Error('ccdf_rr', __('No active shift card is set up in the logbook.', 'ccdf-rhu-roster'));
    }
    $ok = $wpdb->insert(CCDF_DB::t('unit_logs'), array(
        'user_id'    => (int) CCDF_Auth::ctx()['id'],
        'log_date'   => wp_date('Y-m-d'),
        'shift'      => $shift->name,
        'shift_id'   => (int) $shift->id,
        'unit'       => $unit,
        'entry_time' => wp_date('Hi'),
        'category'   => CCDF_RHU_CATEGORY,
        'details'    => $block,
    ), array('%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s'));
    if ($ok === false) {
        error_log('CCDF RHU Roster: log insert failed: ' . $wpdb->last_error);
        return new WP_Error('ccdf_rr', __('Could not save to the shift log.', 'ccdf-rhu-roster'));
    }
    $id = (int) $wpdb->insert_id;
    do_action('ccdf_log_inserted', $id, $unit, CCDF_RHU_CATEGORY);
    return $id;
}
