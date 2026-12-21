<?php
/**
 * Booking Intake: data, settings and logging helpers.
 *
 * Records live in their own table ({prefix}booking_intake). Every addition, change and clearing
 * is ALSO written to the shift log (unit_logs) on the Booking post, as a "BOOKING INTAKE ..." entry
 * that the core logbook shows as a table, so the log is the permanent record.
 */
if (!defined('ABSPATH')) {
    exit;
}

function ccdf_bi_table()
{
    return preg_replace('/[^A-Za-z0-9_]/', '', CCDF_TABLE_PREFIX) . 'booking_intake';
}

/** Log entry titles written by this add-on (the core shows them as tables). */
function ccdf_bi_titles()
{
    $out = array('BOOKING INTAKE ADDED', 'BOOKING WATCH LOG STARTED', 'BOOKING WATCH CHECK');
    foreach (array('BOOKING INTAKE UPDATE', 'BOOKING INTAKE CLEARED') as $t) {
        $out[] = $t;
        $out[] = $t . ' - OVER TIME LIMIT';
        $out[] = $t . ' - TIME WARNING';
    }
    return $out;
}

/** Header colors of those entries: red when the person was over the time limit, yellow in the warning time. */
function ccdf_bi_title_styles()
{
    $out = array('BOOKING WATCH LOG STARTED' => 'red');
    foreach (array('BOOKING INTAKE UPDATE', 'BOOKING INTAKE CLEARED') as $t) {
        $out[$t . ' - OVER TIME LIMIT'] = 'red';
        $out[$t . ' - TIME WARNING']    = 'yellow';
    }
    return $out;
}

/**
 * Time-in-system status of a row at a moment (facility time): 'over', 'warn' or ''.
 * Returns array(status, text) using the adult or juvenile limits.
 */
function ccdf_bi_time_status($row, $flags, $at = null)
{
    $al    = ccdf_bi_settings()['alerts'];
    $juv   = !empty($flags['juvenile']);
    $hours = ccdf_bi_minutes_since($row->time_in, $at) / 60;
    $warn  = (float) ($juv ? $al['juv_warn'] : $al['adult_warn']);
    $over  = (float) ($juv ? $al['juv_over'] : $al['adult_over']);
    $who   = $juv ? 'juvenile' : 'adult';
    if ($hours >= $over) {
        return array('over', 'OVER ' . rtrim(rtrim(number_format($over, 2), '0'), '.') . 'h limit (' . $who . ')');
    }
    if ($hours >= $warn) {
        return array('warn', 'Warning - ' . rtrim(rtrim(number_format($warn, 2), '0'), '.') . 'h or more (' . $who . ')');
    }
    return array('', '');
}

/** Inmate Type choices. */
function ccdf_bi_type_options()
{
    return array('CCSO', 'Marshal', 'ICE', 'Other');
}

/** CCSO Prints does not apply to Marshal inmates. */
function ccdf_bi_flag_blocked($key, $type)
{
    return $key === 'ccso_prints' && $type === 'Marshal';
}

function ccdf_bi_install()
{
    global $wpdb;
    $t  = ccdf_bi_table();
    $cc = $wpdb->get_charset_collate();
    $wpdb->query("CREATE TABLE IF NOT EXISTS `{$t}` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
        `name` varchar(120) NOT NULL,
        `last_name` varchar(60) NOT NULL DEFAULT '',
        `first_name` varchar(60) NOT NULL DEFAULT '',
        `inmate_number` varchar(30) NOT NULL DEFAULT '',
        `inmate_type` varchar(20) NOT NULL DEFAULT '',
        `sex` char(1) NOT NULL DEFAULT '',
        `time_in` datetime NOT NULL,
        `flags` text NOT NULL,
        `ready` tinyint(1) NOT NULL DEFAULT 0,
        `sort_order` int(11) NOT NULL DEFAULT 0,
        `status` varchar(20) NOT NULL DEFAULT 'active',
        `created_by` int(10) unsigned DEFAULT NULL,
        `updated_by` int(10) unsigned DEFAULT NULL,
        `updated_at` datetime DEFAULT NULL,
        `cleared_at` datetime DEFAULT NULL,
        `cleared_by` int(10) unsigned DEFAULT NULL,
        `outcome` varchar(40) NOT NULL DEFAULT '',
        `remarks` varchar(500) NOT NULL DEFAULT '',
        PRIMARY KEY (`id`),
        KEY `idx_status_sort` (`status`, `sort_order`)
    ) ENGINE=InnoDB {$cc}");
    if ($wpdb->last_error) {
        error_log('CCDF Booking Intake: could not create ' . $t . ': ' . $wpdb->last_error);
        return;
    }
    // A log category for the entries this add-on writes (kept if an administrator renames or hides others).
    $LC  = CCDF_DB::t('log_categories');
    $cat = ccdf_bi_settings()['category'];
    if ($cat !== '' && !$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$LC}` WHERE category_name = %s", $cat))) {
        $next = (int) $wpdb->get_var("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM `{$LC}`");
        $wpdb->insert($LC, array('category_name' => $cat, 'sort_order' => $next, 'is_active' => 1));
    }
    // 1.5: separate Last Name / First Name and an Inmate Number (older rows: split "Last, First").
    foreach (array('last_name' => "varchar(60) NOT NULL DEFAULT '' AFTER `name`", 'first_name' => "varchar(60) NOT NULL DEFAULT '' AFTER `last_name`",
                   'inmate_number' => "varchar(30) NOT NULL DEFAULT '' AFTER `first_name`",
                   'inmate_type' => "varchar(20) NOT NULL DEFAULT '' AFTER `inmate_number`") as $col => $def) {
        if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$t}` LIKE %s", $col))) {
            $wpdb->query("ALTER TABLE `{$t}` ADD COLUMN `{$col}` {$def}");
        }
    }
    foreach ((array) $wpdb->get_results("SELECT id, name FROM `{$t}` WHERE last_name = '' AND first_name = ''") as $r) {
        $parts = array_map('trim', explode(',', (string) $r->name, 2));
        $wpdb->update($t, array('last_name' => mb_substr($parts[0], 0, 60), 'first_name' => mb_substr($parts[1] ?? '', 0, 60)), array('id' => (int) $r->id));
    }
    // 1.9: booking watch log started (time / who), set from the 8-hour alert.
    // 1.10: security checks while on watch (last check, who, and the randomly chosen time of the next one).
    foreach (array('watch_at' => 'datetime DEFAULT NULL AFTER `remarks`', 'watch_by' => 'int(10) unsigned DEFAULT NULL AFTER `watch_at`',
                   'last_check_at' => 'datetime DEFAULT NULL AFTER `watch_by`', 'last_check_by' => 'int(10) unsigned DEFAULT NULL AFTER `last_check_at`',
                   'next_check_at' => 'datetime DEFAULT NULL AFTER `last_check_by`') as $col => $def) {
        if (!$wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$t}` LIKE %s", $col))) {
            $wpdb->query("ALTER TABLE `{$t}` ADD COLUMN `{$col}` {$def}");
        }
    }
    // 1.4: Ready for Release is an ordinary check box; copy the old `ready` column into flags.ready once.
    if ((int) get_option('ccdf_bi_db_version', 0) < 2) {
        foreach ((array) $wpdb->get_results("SELECT id, flags FROM `{$t}` WHERE ready = 1") as $r) {
            $f = json_decode((string) $r->flags, true);
            $f = is_array($f) ? $f : array();
            $f['ready'] = true;
            $wpdb->update($t, array('flags' => wp_json_encode($f)), array('id' => (int) $r->id));
        }
    }
    // 1.8.3: entries saved before 1.8.1 could carry the twin shift card (A instead of C, B instead of D).
    if ((int) get_option('ccdf_bi_db_version', 0) < 5 && function_exists('ccdf_fix_twin_shift_cards')) {
        $n = ccdf_fix_twin_shift_cards(ccdf_bi_settings()['category'] ?: 'BOOKING INTAKE', array('BOOKING INTAKE'));
        if ($n && function_exists('ccdf_audit')) {
            ccdf_audit('booking_intake_shift_repair', 'log_entry', null, array('entries_fixed' => $n));
        }
    }
    // 1.10: people already on watch get their first random check time.
    foreach ((array) $wpdb->get_col("SELECT id FROM `{$t}` WHERE status = 'active' AND watch_at IS NOT NULL AND next_check_at IS NULL") as $id) {
        $wpdb->update($t, array('next_check_at' => ccdf_bi_next_check_time()), array('id' => (int) $id));
    }
    // 1.12: cells / locations live in their own table (Admin Panel > Booking Intake > Cells).
    $ct = ccdf_bi_cells_table();
    ccdf_bi_cells_cache_reset();
    if (!ccdf_bi_cells() && !get_option('ccdf_bi_cells_migrated')) {
        // The 1.11 cell list (settings) moves into the cells list once.
        $s    = (array) get_option('ccdf_bi_settings', array());
        $def  = (string) ($s['cell_default'] ?? '');
        $list = array();
        foreach (array_values(array_filter(array_map('strval', (array) ($s['cells'] ?? array())), 'strlen')) as $i => $name) {
            $list[] = array('id' => 0, 'name' => mb_substr($name, 0, 40), 'color' => '', 'active' => 1, 'default' => $name === $def ? 1 : 0, 'order' => $i + 1);
        }
        if ($list) {
            ccdf_bi_cells_write($list);
        }
        update_option('ccdf_bi_cells_migrated', 1, false);
    }
    // A person's cell is kept with their record (flags: __cell_id / __cell name). Sites where the 1.11 `cell`
    // column was added: copy those values over once.
    if ($wpdb->get_var("SHOW COLUMNS FROM `{$t}` LIKE 'cell'")) {
        $byname = array();
        foreach (ccdf_bi_cells() as $c) {
            $byname[strtolower($c->name)] = (int) $c->id;
        }
        foreach ((array) $wpdb->get_results("SELECT id, flags, cell FROM `{$t}` WHERE cell <> ''") as $r) {
            $f = json_decode((string) $r->flags, true);
            $f = is_array($f) ? $f : array();
            if (!isset($f['__cell'])) {
                $f['__cell']    = (string) $r->cell;
                $f['__cell_id'] = $byname[strtolower((string) $r->cell)] ?? 0;
                $wpdb->update($t, array('flags' => wp_json_encode($f)), array('id' => (int) $r->id));
            }
        }
    }
    ccdf_bi_cells_cache_reset();
    // Only record the update as done when the table really has every column; otherwise try again later
    // and show the database's own error message in Admin Panel > Booking Intake.
    $missing = ccdf_bi_missing_columns();
    if ($missing) {
        update_option('ccdf_bi_schema_error', 'The intake table ' . $t . ' is missing column(s) ' . implode(', ', $missing)
            . ($wpdb->last_error ? ' (database said: ' . $wpdb->last_error . ')' : '') . '.', false);
        set_transient('ccdf_bi_schema_retry', 1, 10 * MINUTE_IN_SECONDS);
        return;
    }
    delete_option('ccdf_bi_schema_error');
    update_option('ccdf_bi_db_version', CCDF_BI_DB_VERSION);
}

function ccdf_bi_cells_table()
{
    return preg_replace('/[^A-Za-z0-9_]/', '', CCDF_TABLE_PREFIX) . 'booking_cells';
}

/** Columns the intake table must have (added over time by ccdf_bi_install). */
function ccdf_bi_missing_columns()
{
    global $wpdb;
    $have = array_map('strtolower', (array) $wpdb->get_col('SHOW COLUMNS FROM `' . ccdf_bi_table() . '`', 0));   // phpcs:ignore
    if (!$have) {
        return array('(table not found)');
    }
    return array_values(array_diff(array('last_name', 'first_name', 'inmate_number', 'inmate_type', 'watch_at', 'watch_by', 'last_check_at', 'last_check_by', 'next_check_at'), $have));
}

// ---------------------------------------------------------------- cells / locations
function ccdf_bi_cells_cache_reset()
{
    $GLOBALS['ccdf_bi_cells_cache'] = null;
}

/** Creates the cells table if needed. Returns '' when it is there, otherwise the database's error. */
function ccdf_bi_create_cells_table()
{
    global $wpdb;
    $ct = ccdf_bi_cells_table();
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ct)) === $ct) {
        return '';
    }
    $wpdb->query("CREATE TABLE IF NOT EXISTS `{$ct}` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
        `name` varchar(40) NOT NULL,
        `color` varchar(7) NOT NULL DEFAULT '',
        `sort_order` int(11) NOT NULL DEFAULT 0,
        `is_active` tinyint(1) NOT NULL DEFAULT 1,
        `is_default` tinyint(1) NOT NULL DEFAULT 0,
        `created_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_order` (`sort_order`)
    ) ENGINE=InnoDB " . $wpdb->get_charset_collate());
    $err = (string) $wpdb->last_error;
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ct)) === $ct) {
        return '';
    }
    return $err !== '' ? $err : 'the table was not created (no error was given)';
}

/**
 * Where the cell list is kept: 'table' ({prefix}booking_cells) or, if this site's database would not
 * create or change that table, 'settings' (WordPress options, which always save). The reason is kept in
 * the option ccdf_bi_cells_error and shown in Admin Panel > Booking Intake.
 */
function ccdf_bi_cells_mode()
{
    if (get_option('ccdf_bi_cells_mode') === 'settings') {
        return 'settings';
    }
    if (isset($GLOBALS['ccdf_bi_cells_table_ok'])) {
        return $GLOBALS['ccdf_bi_cells_table_ok'] ? 'table' : 'settings';
    }
    $err = ccdf_bi_create_cells_table();
    $GLOBALS['ccdf_bi_cells_table_ok'] = $err === '';
    if ($err !== '') {
        ccdf_bi_cells_use_settings('The cells table ' . ccdf_bi_cells_table() . ' could not be created: ' . $err);
        return 'settings';
    }
    return 'table';
}

/** Switches the cell list to the WordPress settings store, copying whatever the table holds. */
function ccdf_bi_cells_use_settings($why)
{
    global $wpdb;
    $rows = array();
    $ct   = ccdf_bi_cells_table();
    if (get_option('ccdf_bi_cells_mode') !== 'settings' && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ct)) === $ct) {
        $rows = (array) $wpdb->get_results("SELECT id, name, color, sort_order, is_active, is_default FROM `{$ct}` ORDER BY sort_order ASC, id ASC", ARRAY_A);
    }
    $store = (array) get_option('ccdf_bi_cells_list', array());
    if (!$rows && empty($store['rows'])) {
        // Nothing in a table: start from the 1.11 cell list kept in the settings, if there was one.
        $s   = (array) get_option('ccdf_bi_settings', array());
        $def = (string) ($s['cell_default'] ?? '');
        foreach (array_values(array_filter(array_map('strval', (array) ($s['cells'] ?? array())), 'strlen')) as $i => $name) {
            $rows[] = array('id' => $i + 1, 'name' => mb_substr($name, 0, 40), 'color' => '', 'sort_order' => $i + 1, 'is_active' => 1, 'is_default' => $name === $def ? 1 : 0);
        }
    }
    if ($rows && empty($store['rows'])) {
        $next = 1;
        foreach ($rows as $r) {
            $next = max($next, (int) $r['id'] + 1);
        }
        update_option('ccdf_bi_cells_list', array('next' => $next, 'rows' => $rows), false);
    }
    update_option('ccdf_bi_cells_mode', 'settings', false);
    update_option('ccdf_bi_cells_error', (string) $why, false);
    error_log('CCDF Booking Intake: cells kept in WordPress settings. ' . $why);
    ccdf_bi_cells_cache_reset();
}

/**
 * Saves the whole cell list (rows in screen order: id (0 = new), name, color, active, default) and removes
 * cells whose id is in $delete. Returns '' or a note when the list had to move to the settings store.
 */
function ccdf_bi_cells_write($list, $delete = array())
{
    global $wpdb;
    usort($list, function ($a, $b) { return $a['order'] <=> $b['order']; });
    $note = '';
    if (ccdf_bi_cells_mode() === 'table') {
        $t   = ccdf_bi_cells_table();
        $err = '';
        $n   = 0;
        foreach ($list as &$r) {
            $data = array('name' => $r['name'], 'color' => $r['color'], 'sort_order' => ++$n, 'is_active' => (int) $r['active'], 'is_default' => $r['default'] && $r['active'] ? 1 : 0);
            if ($r['id'] && $wpdb->get_var($wpdb->prepare("SELECT id FROM `{$t}` WHERE id = %d", $r['id']))) {
                if ($wpdb->update($t, $data, array('id' => (int) $r['id'])) === false) {
                    $err = $wpdb->last_error ?: 'update failed';
                    break;
                }
            } else {
                if (!$wpdb->insert($t, $data + array('created_at' => current_time('mysql')))) {
                    $err = $wpdb->last_error ?: 'insert failed';
                    break;
                }
                $r['id'] = (int) $wpdb->insert_id;
            }
        }
        unset($r);
        if ($err === '') {
            foreach ($delete as $id) {
                if ($wpdb->delete($t, array('id' => (int) $id)) === false) {
                    $err = $wpdb->last_error ?: 'delete failed';
                    break;
                }
            }
        }
        if ($err === '') {
            // Read it back: the table must now hold exactly this list.
            $got  = (array) $wpdb->get_col("SELECT name FROM `{$t}` ORDER BY sort_order ASC, id ASC");
            $want = array_map(function ($r) { return $r['name']; }, $list);
            if ($got !== $want) {
                $err = 'the table did not keep the changes';
            }
        }
        ccdf_bi_cells_cache_reset();
        if ($err === '') {
            return '';
        }
        ccdf_bi_cells_use_settings('Saving to the cells table ' . $t . ' failed: ' . $err);
        $note = 'The cells could not be saved in their database table (' . $err . '), so they are now kept with the Booking Intake settings instead. Everything works the same.';
    }
    // Settings store.
    $store = wp_parse_args((array) get_option('ccdf_bi_cells_list', array()), array('next' => 1, 'rows' => array()));
    $next  = max(1, (int) $store['next']);
    foreach ((array) $store['rows'] as $r) {
        $next = max($next, (int) $r['id'] + 1);
    }
    $rows = array();
    $n    = 0;
    foreach ($list as $r) {
        $id = (int) $r['id'] ?: $next++;
        $rows[] = array('id' => $id, 'name' => $r['name'], 'color' => $r['color'], 'sort_order' => ++$n, 'is_active' => (int) $r['active'], 'is_default' => $r['default'] && $r['active'] ? 1 : 0);
    }
    update_option('ccdf_bi_cells_list', array('next' => $next, 'rows' => $rows), false);
    ccdf_bi_cells_cache_reset();
    return $note;
}

/** All cells (or only the ones shown), in order: objects with id, name, color, sort_order, is_active, is_default. */
function ccdf_bi_cells($active_only = false)
{
    global $wpdb;
    if (!isset($GLOBALS['ccdf_bi_cells_cache']) || !is_array($GLOBALS['ccdf_bi_cells_cache'])) {
        if (ccdf_bi_cells_mode() === 'table') {
            $rows = $wpdb->get_results('SELECT id, name, color, sort_order, is_active, is_default FROM `' . ccdf_bi_cells_table() . '` ORDER BY sort_order ASC, id ASC');
        } else {
            $store = (array) get_option('ccdf_bi_cells_list', array());
            $rows  = array_map(function ($r) { return (object) $r; }, (array) ($store['rows'] ?? array()));
        }
        $GLOBALS['ccdf_bi_cells_cache'] = is_array($rows) ? $rows : array();
    }
    $all = $GLOBALS['ccdf_bi_cells_cache'];
    return $active_only ? array_values(array_filter($all, function ($c) { return (int) $c->is_active === 1; })) : $all;
}

function ccdf_bi_cell($id)
{
    foreach (ccdf_bi_cells() as $c) {
        if ((int) $c->id === (int) $id) {
            return $c;
        }
    }
    return null;
}

/** Id of the cell already selected when someone is added (0 = none). */
function ccdf_bi_cell_default_id()
{
    foreach (ccdf_bi_cells(true) as $c) {
        if ((int) $c->is_default === 1) {
            return (int) $c->id;
        }
    }
    return 0;
}

/** A person's cell: array(id, name, color). A renamed cell shows its new name; a removed one keeps the saved name. */
function ccdf_bi_row_cell($row)
{
    $f    = is_array($row) ? $row : json_decode((string) ($row->flags ?? ''), true);
    $f    = is_array($f) ? $f : array();
    $id   = (int) ($f['__cell_id'] ?? 0);
    $name = (string) ($f['__cell'] ?? (is_object($row) ? ($row->cell ?? '') : ''));
    $c    = $id ? ccdf_bi_cell($id) : null;
    return array('id' => $c ? (int) $c->id : $id, 'name' => $c ? (string) $c->name : $name, 'color' => $c ? (string) $c->color : '');
}

/** Facility-local datetime of the next security check: a random 11-15 minutes (settings) from now. */
function ccdf_bi_next_check_time($from = null)
{
    $w   = ccdf_bi_settings()['watch'];
    $min = (int) round(60 * (float) $w['check_min']);
    $max = max($min, (int) round(60 * (float) $w['check_max']));
    $base = $from ? strtotime($from) : current_time('timestamp');
    return gmdate('Y-m-d H:i:s', $base + wp_rand($min, $max));
}

// ---------------------------------------------------------------- settings
/**
 * Check-box columns (in display order). Each: key, label, active (shown), color (row color when
 * checked, '' = none) and who (who can check it: 'all' = everyone using the board, 'supervisors').
 */
function ccdf_bi_default_columns()
{
    return array(
        array('key' => 'juvenile', 'label' => 'Juvenile', 'active' => 1, 'color' => '#fbcfe8', 'who' => 'all'),
        array('key' => 'ccso_prints', 'label' => 'CCSO Prints', 'active' => 1, 'color' => '', 'who' => 'all'),
        array('key' => 'medical', 'label' => 'Medical', 'active' => 1, 'color' => '', 'who' => 'all'),
        array('key' => 'booked', 'label' => 'Booked', 'active' => 1, 'color' => '', 'who' => 'all'),
        array('key' => 'scanned', 'label' => 'Scanned', 'active' => 1, 'color' => '', 'who' => 'all'),
        array('key' => 'ready', 'label' => 'Ready for Release', 'active' => 1, 'color' => '#dcfce7', 'who' => 'all', 'group' => 'Release or Housing'),
        array('key' => 'housing', 'label' => 'Ready for Housing', 'active' => 1, 'color' => '#bfdbfe', 'who' => 'all', 'group' => 'Release or Housing'),
    );
}

function ccdf_bi_normalize_column($c)
{
    $c = (array) $c;
    $color = isset($c['color']) ? strtolower((string) sanitize_hex_color((string) $c['color'])) : '';
    return array(
        'key'    => sanitize_key((string) ($c['key'] ?? '')),
        'label'  => (string) ($c['label'] ?? ''),
        'active' => !empty($c['active']) ? 1 : 0,
        'color'  => $color,
        'who'    => ($c['who'] ?? '') === 'supervisors' ? 'supervisors' : 'all',
        // Boxes with the same group are either/or: checking one unchecks the others.
        'group'  => mb_substr(sanitize_text_field((string) ($c['group'] ?? '')), 0, 30),
    );
}

/** "Last, First" as one display name. */
function ccdf_bi_full_name($last, $first)
{
    $last  = trim((string) $last);
    $first = trim((string) $first);
    return $first === '' ? $last : ($last === '' ? $first : $last . ', ' . $first);
}

function ccdf_bi_settings()
{
    $def = array(
        'cols_v'   => 3,
        'page_id'  => 0,
        'post'     => '',                    // Booking post name ('' = first active post named like "Booking")
        'access_posts' => array(),           // posts whose Shift Log Entry screen shows the BOOKING INTAKE button (empty = the Booking post)
        'view_posts'   => array(),           // posts that can open the board read-only (BOOKING INTAKE (VIEW ONLY) button)
        'category' => 'BOOKING INTAKE',
        'cells'    => array(),               // 1.11 only (moved to the booking_cells table in 1.12)
        'cell_default' => '',                // 1.11 only
        // How the BOOKING INTAKE button on the Shift Log Entry screen opens the board.
        'open_in'      => 'tab',             // tab | window | same
        'columns'  => ccdf_bi_default_columns(),
        // Board column widths in pixels (0 = automatic). Names are never made narrower than the name in them.
        'widths'   => array('cell' => 0, 'last' => 0, 'first' => 0, 'number' => 0, 'type' => 0, 'time' => 0, 'sex' => 0, 'flags' => 0, 'act' => 0),
        // Booking watch log: pop-up + sound once someone has been in booking this long, until the watch log is marked started.
        'watch'    => array(
            'enabled'    => 1,
            'hours'      => 8,
            'sound'      => 1,
            'repeat'     => 5,          // minutes between reminders while not marked started
            'doc_source' => 'builtin',  // builtin (form included with the plugin) | media (PDF in the Media Library) | url (link) | none
            'doc_id'     => 0,
            'doc_url'    => '',
            // Security checks while on watch: a reminder at a random time 11-15 minutes after each check.
            'check_enabled' => 1,
            'check_min'     => 11,
            'check_max'     => 15,
            'check_text'    => 'According to FMJS, the inmate check must be conducted every 15 minutes at random intervals.',
            'check_log'     => 0,       // also write each completed check to the Booking shift log
        ),
        // Row colors for sex T and time-in-system warnings (hours) for adults and juveniles.
        'alerts'   => array(
            'juvenile_key' => 'juvenile',
            'trans_color'  => '#d8b4fe',        // Sex "T"
            'warn_color'   => '#fde68a',
            'over_color'   => '#fca5a5',
            'adult_warn'   => 7,
            'adult_over'   => 8,
            'juv_warn'     => 5,
            'juv_over'     => 6,
        ),
    );
    $raw = (array) get_option('ccdf_bi_settings', array());
    $s   = wp_parse_args($raw, $def);
    $s['alerts'] = wp_parse_args((array) $s['alerts'], $def['alerts']);
    $s['watch']  = wp_parse_args((array) $s['watch'], $def['watch']);
    $s['widths'] = array_map('intval', array_intersect_key(wp_parse_args((array) $s['widths'], $def['widths']), $def['widths']));
    if (!is_array($s['columns']) || !$s['columns']) {
        $s['columns'] = $def['columns'];
    }
    // Settings saved before 1.4: Ready for Release was a separate setting and juvenile had its own color.
    if ($raw && (int) ($raw['cols_v'] ?? 1) < 2) {
        $keys = array_column($s['columns'], 'key');
        foreach ($s['columns'] as &$c) {
            if (($c['key'] ?? '') === ($s['alerts']['juvenile_key'] ?? '') && empty($c['color'])) {
                $c['color'] = $raw['alerts']['juvenile_color'] ?? '#fbcfe8';
            }
        }
        unset($c);
        if (!in_array('ready', $keys, true)) {
            $old = (array) ($raw['ready'] ?? array());
            $s['columns'][] = array('key' => 'ready', 'label' => $old['label'] ?? 'Ready for Release', 'active' => isset($old['active']) ? (int) $old['active'] : 1,
                'color' => $old['color'] ?? '#dcfce7', 'who' => (($old['who'] ?? '') === 'admins') ? 'supervisors' : 'all');
        }
        if (!in_array('housing', $keys, true)) {
            $s['columns'][] = array('key' => 'housing', 'label' => 'Ready for Housing', 'active' => 1, 'color' => '#bfdbfe', 'who' => 'all');
        }
        $s['cols_v'] = 2;
        unset($s['ready']);
        $s['columns'] = array_map('ccdf_bi_normalize_column', $s['columns']);
        update_option('ccdf_bi_settings', $s, false);
    }
    // 1.5: Ready for Release and Ready for Housing are either/or.
    if ($raw && (int) ($raw['cols_v'] ?? 1) < 3) {
        foreach ($s['columns'] as &$c) {
            if (in_array($c['key'] ?? '', array('ready', 'housing'), true) && empty($c['group'])) {
                $c['group'] = 'Release or Housing';
            }
        }
        unset($c);
        $s['cols_v']  = 3;
        $s['columns'] = array_map('ccdf_bi_normalize_column', $s['columns']);
        update_option('ccdf_bi_settings', $s, false);
    }
    $s['columns'] = array_map('ccdf_bi_normalize_column', $s['columns']);
    $s['alerts']['juvenile_key'] = 'juvenile';   // juvenile time limits follow the built-in Juvenile check box
    return $s;
}

/** Check-box columns currently shown (in order). */
function ccdf_bi_active_columns()
{
    return array_values(array_filter(ccdf_bi_settings()['columns'], function ($c) {
        return !empty($c['active']);
    }));
}

/** The board columns whose width can be set (Admin Panel > Booking Intake > Column widths). */
function ccdf_bi_width_columns()
{
    return array('cell' => 'Cell', 'last' => 'Last Name', 'first' => 'First Name', 'number' => 'Inmate Number', 'type' => 'Inmate Type',
        'time' => 'Time In System', 'sex' => 'Sex', 'flags' => 'Each check-box column', 'act' => 'Clear from Board');
}

function ccdf_bi_sex_options()
{
    return array('M', 'F', 'T');
}

/** Name of the Booking post the log entries go to. */
function ccdf_bi_booking_post()
{
    global $wpdb;
    $set = trim((string) ccdf_bi_settings()['post']);
    if ($set !== '') {
        return $set;
    }
    // The main Booking post: a post named exactly "Booking" first, then one starting with "Booking", then any containing it.
    $name = $wpdb->get_var("SELECT unit_name FROM `" . CCDF_DB::t('post') . "` WHERE is_active = 1 AND unit_name LIKE '%booking%'
        ORDER BY (LOWER(TRIM(unit_name)) = 'booking') DESC, (LOWER(TRIM(unit_name)) LIKE 'booking%') DESC, sort_order ASC, id ASC LIMIT 1");
    return $name ? (string) $name : 'Booking';
}

/** Posts with booking access: their Shift Log Entry screen shows the BOOKING INTAKE button. */
function ccdf_bi_access_posts()
{
    $list = array_values(array_filter(array_map('strval', (array) (ccdf_bi_settings()['access_posts'] ?? array()))));
    return $list ? $list : array(ccdf_bi_booking_post());
}

/** Posts that see the board read-only (a post with full access is never read-only). */
function ccdf_bi_view_posts()
{
    $list = array_values(array_filter(array_map('strval', (array) (ccdf_bi_settings()['view_posts'] ?? array()))));
    return array_values(array_diff($list, ccdf_bi_access_posts()));
}

function ccdf_bi_page_url()
{
    $pid = (int) ccdf_bi_settings()['page_id'];
    return ($pid && get_post_status($pid) === 'publish') ? get_permalink($pid) : '';
}

// ---------------------------------------------------------------- duplicates
/**
 * People already on the board with the same name (last + first, ignoring case and extra spaces).
 * 'exact' = one whose inmate number also matches (both filled in); 'names' = the same name only.
 */
function ccdf_bi_duplicates($last, $first, $number, $exclude_id = 0)
{
    global $wpdb;
    $norm = function ($s) { return strtolower(preg_replace('/\s+/u', ' ', trim((string) $s))); };
    $out  = array('exact' => null, 'names' => array());
    $rows = $wpdb->get_results($wpdb->prepare('SELECT id, last_name, first_name, inmate_number, time_in, flags FROM `' . ccdf_bi_table() . "` WHERE status = 'active' AND id <> %d", (int) $exclude_id));
    foreach ((array) $rows as $r) {
        if ($norm($r->last_name) !== $norm($last) || $norm($r->first_name) !== $norm($first)) {
            continue;
        }
        if ($norm($number) !== '' && $norm($r->inmate_number) === $norm($number)) {
            $out['exact'] = $r;
        } else {
            $out['names'][] = $r;
        }
    }
    return $out;
}

/** "SMITH, JOHN (#123) - Cell 4 - in system since 11/26/2026 0842" for messages. */
function ccdf_bi_duplicate_label($r)
{
    $cell = ccdf_bi_row_cell($r);
    return ccdf_bi_full_name($r->last_name, $r->first_name) . ($r->inmate_number !== '' ? ' (#' . $r->inmate_number . ')' : '')
        . ($cell['name'] !== '' ? ' - Cell ' . $cell['name'] : '') . ' - in system since ' . mysql2date('m/d/Y Hi', $r->time_in);
}

// ---------------------------------------------------------------- people
/** Facility logbook users (not view-only outside accounts) use the board. */
function ccdf_bi_can_use()
{
    $c = CCDF_Auth::ctx();
    return $c['status'] === 'ok' && empty($c['is_external']) && ccdf_bi_on_access_post();
}

/** Is the user working a post with booking access? (WordPress Administrators always are.) */
function ccdf_bi_on_access_post()
{
    return function_exists('ccdf_user_on_posts') && ccdf_user_on_posts(ccdf_bi_access_posts());
}

/** Is the user working a view-only post? */
function ccdf_bi_on_view_post()
{
    return ccdf_bi_view_posts() && function_exists('ccdf_user_on_posts') && ccdf_user_on_posts(ccdf_bi_view_posts());
}

/** Can see the board: full access, or a view-only post. */
function ccdf_bi_can_view()
{
    $c = CCDF_Auth::ctx();
    return $c['status'] === 'ok' && empty($c['is_external']) && (ccdf_bi_on_access_post() || ccdf_bi_on_view_post());
}

/** Sees the board read-only (working a view-only post). */
function ccdf_bi_read_only()
{
    return ccdf_bi_can_view() && !ccdf_bi_can_use();
}

/** The Booking Intake settings are for site administrators and logbook Admins (Super Users). */
function ccdf_bi_can_admin()
{
    return ccdf_can_settings();
}

/** Supervisors: logbook Supervisor / Admin role, or a WordPress Administrator. */
function ccdf_bi_is_supervisor()
{
    return ccdf_bi_can_use() && (current_user_can('manage_options') || !empty(CCDF_Auth::ctx()['is_supervisor']));
}

/** Can the current user check / uncheck this column? */
function ccdf_bi_can_mark($col)
{
    return ccdf_bi_can_use() && (($col['who'] ?? 'all') !== 'supervisors' || ccdf_bi_is_supervisor());
}

// ---------------------------------------------------------------- records
function ccdf_bi_fmt_elapsed($minutes)
{
    $minutes = max(0, (int) $minutes);
    return sprintf('%dh %02dm', intdiv($minutes, 60), $minutes % 60);
}

/** Minutes between a facility-local datetime and now (or another facility-local datetime). */
function ccdf_bi_minutes_since($from, $to = null)
{
    $tz = wp_timezone();
    try {
        $a = new DateTime($from, $tz);
        $b = $to ? new DateTime($to, $tz) : new DateTime('now', $tz);
    } catch (Exception $e) {
        return 0;
    }
    return (int) floor(($b->getTimestamp() - $a->getTimestamp()) / 60);
}

function ccdf_bi_shape($r)
{
    $flags = json_decode((string) $r->flags, true);
    return array(
        'id'         => (int) $r->id,
        'name'       => $r->name,
        'last_name'  => (string) ($r->last_name ?? ''),
        'first_name' => (string) ($r->first_name ?? ''),
        'number'     => (string) ($r->inmate_number ?? ''),
        'type'       => (string) ($r->inmate_type ?? ''),
        'cell'       => ccdf_bi_row_cell($r)['name'],
        'cell_id'    => ccdf_bi_row_cell($r)['id'],
        'cell_color' => ccdf_bi_row_cell($r)['color'],
        'sex'        => $r->sex,
        'time_in'    => mysql2date('m/d/y Hi', $r->time_in),   // board: mm/dd/yy (the log keeps the full year)
        'time_in_ms' => (int) (strtotime(get_gmt_from_date($r->time_in)) * 1000),
        'flags'      => is_array($flags) ? $flags : array(),
        'sort_order' => (int) $r->sort_order,
        'watch_at'   => !empty($r->watch_at) ? mysql2date('m/d/Y Hi', $r->watch_at) : '',
        'watch_by'   => !empty($r->watch_at) ? ccdf_bi_user_name((int) ($r->watch_by ?? 0)) : '',
        'last_check'    => !empty($r->last_check_at) ? mysql2date('Hi', $r->last_check_at) : '',
        'last_check_ms' => !empty($r->last_check_at) ? (int) (strtotime(get_gmt_from_date($r->last_check_at)) * 1000) : 0,
        'last_check_by' => !empty($r->last_check_at) ? ccdf_bi_user_name((int) ($r->last_check_by ?? 0)) : '',
        'next_check_ms' => (!empty($r->watch_at) && !empty($r->next_check_at)) ? (int) (strtotime(get_gmt_from_date($r->next_check_at)) * 1000) : 0,
        'watch_ms'      => !empty($r->watch_at) ? (int) (strtotime(get_gmt_from_date($r->watch_at)) * 1000) : 0,
    );
}

/** Logbook display name of a logbook user id ('' if unknown). */
function ccdf_bi_user_name($id)
{
    global $wpdb;
    static $cache = array();
    if (!$id) {
        return '';
    }
    if (!isset($cache[$id])) {
        $cache[$id] = (string) $wpdb->get_var($wpdb->prepare('SELECT display_name FROM `' . CCDF_DB::t('users') . '` WHERE id = %d', $id));
    }
    return $cache[$id];
}

/** The Booking Watch Log form: array(url, name, same_site) or null when none is set. */
function ccdf_bi_watch_doc()
{
    $w = ccdf_bi_settings()['watch'];
    if ($w['doc_source'] === 'builtin') {
        return array('url' => CCDF_BI_URL . 'assets/booking-watch-log.pdf', 'name' => 'Booking Watch Log.pdf', 'same_site' => true);
    }
    if ($w['doc_source'] === 'media' && (int) $w['doc_id'] > 0) {
        $url = wp_get_attachment_url((int) $w['doc_id']);
        if ($url) {
            return array('url' => $url, 'name' => basename((string) get_attached_file((int) $w['doc_id'])) ?: 'booking-watch-log.pdf', 'same_site' => true);
        }
    }
    if ($w['doc_source'] === 'url' && $w['doc_url'] !== '') {
        $host = wp_parse_url($w['doc_url'], PHP_URL_HOST);
        return array('url' => $w['doc_url'], 'name' => basename((string) wp_parse_url($w['doc_url'], PHP_URL_PATH)) ?: 'booking-watch-log',
            'same_site' => !$host || strtolower($host) === strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)));
    }
    return null;
}

function ccdf_bi_active_rows()
{
    global $wpdb;
    $rows = $wpdb->get_results("SELECT * FROM `" . ccdf_bi_table() . "` WHERE status = 'active' ORDER BY sort_order ASC, id ASC");
    return array_map('ccdf_bi_shape', (array) $rows);
}

function ccdf_bi_get($id)
{
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM `" . ccdf_bi_table() . "` WHERE id = %d", $id));
}

// ---------------------------------------------------------------- shift log
/** The shift card running now (facility time), or the first active card. */
function ccdf_bi_current_shift()
{
    // The shift card the officer chose on the Shift Log setup screen (see ccdf_shift_card_for_user in the core plugin).
    return ccdf_shift_card_for_user();
}

/** "Label: value" block, one line each. */
function ccdf_bi_block($title, $pairs)
{
    $out = $title;
    foreach ($pairs as $label => $val) {
        $val  = trim(preg_replace('/[\r\n\t]+/', ' ', (string) $val));
        $out .= "\n{$label}: " . ($val === '' ? 'N/A' : $val);
    }
    return $out;
}

/** Adds an entry to the Booking post's shift log. Returns the new id or WP_Error. */
function ccdf_bi_write_log($block)
{
    global $wpdb;
    $shift = ccdf_bi_current_shift();
    if (!$shift) {
        return new WP_Error('ccdf_bi', __('No active shift card is set up in the logbook.', 'ccdf-booking-intake'));
    }
    $unit = ccdf_bi_booking_post();
    $cat  = ccdf_bi_settings()['category'] ?: CCDF_DEFAULT_CATEGORY;
    $ok   = $wpdb->insert(CCDF_DB::t('unit_logs'), array(
        'user_id'    => (int) CCDF_Auth::ctx()['id'],
        'log_date'   => wp_date('Y-m-d'),
        'shift'      => $shift->name,
        'shift_id'   => (int) $shift->id,
        'unit'       => $unit,
        'entry_time' => wp_date('Hi'),
        'category'   => $cat,
        'details'    => $block,
    ), array('%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s'));
    if ($ok === false) {
        error_log('CCDF Booking Intake: log insert failed: ' . $wpdb->last_error);
        return new WP_Error('ccdf_bi', __('Could not save to the shift log.', 'ccdf-booking-intake'));
    }
    $id = (int) $wpdb->insert_id;
    do_action('ccdf_log_inserted', $id, $unit, $cat);
    return $id;
}
