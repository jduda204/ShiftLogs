<?php
/**
 * Built-in modules (Booking Intake, Central Control, RHU Roster).
 * Each lives in modules/<folder>/ and is loaded only when it is switched on in Admin Panel > Modules.
 * Modules talk to the logbook only through the same hooks the separate add-on plugins used.
 * Settings and data keep their names (ccdf_bi_*, ccdf_cc_*, ccdf_rr_* options and the sl_booking_* tables),
 * so turning a module off and on again, or moving from the old separate plugins, keeps everything.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** The modules: key => title, description, folder, the old separate plugin it replaces, its page shortcode(s). */
function ccdf_modules()
{
    return array(
        'booking_intake' => array(
            'title'  => '📋 Booking Intake',
            'desc'   => 'The live Booking Intake board on its own page ([ccdf_booking_intake]): one row per person in intake, time in system, cells, check boxes, booking watch log and security check reminders. Adds the 📋 BOOKING INTAKE and ➕ BOOKING INTAKE buttons to the Shift Log Entry screen on the posts chosen in its settings.',
            'folder' => 'booking-intake',
            'plugin' => 'ccdf-booking-intake/ccdf-booking-intake.php',
            'const'  => 'CCDF_BI_DIR',
            'codes'  => array('ccdf_booking_intake'),
        ),
        'central_control' => array(
            'title'  => '⏱️ Central Control',
            'desc'   => 'Count times with STOP MOVEMENT and COUNT TIME pop-ups (and alarm) on the Shift Log of officers working a Central Control post, plus the 🧱 FENCE CHECK STARTED / ✅ FENCE CHECK COMPLETED button.',
            'folder' => 'central-control',
            'plugin' => 'ccdf-booking-intake/ccdf-booking-intake.php',
            'const'  => 'CCDF_BI_DIR',          // the old Booking Intake plugin carried Central Control
            'codes'  => array('ccdf_central_control'),
        ),
        'rhu_roster' => array(
            'title'  => '🔒 RHU Roster',
            'desc'   => 'The RHU Roster on its own page ([ccdf_rhu_roster]), built from the shift log\'s RHU entries; supervisors can correct records and release inmates. Adds the RHU ROSTER button to the Shift Log Entry screen on the RHU post.',
            'folder' => 'rhu-roster',
            'plugin' => 'ccdf-rhu-roster/ccdf-rhu-roster.php',
            'const'  => 'CCDF_RR_DIR',
            'codes'  => array('ccdf_rhu_roster'),
        ),
        'shift_report' => array(
            'title'  => '📄 End of Shift Report',
            'desc'   => 'The End of Shift Report: a 📄 End of Shift Report tab on the Shift Log for the ranks chosen in its settings. Filled in stages (Beginning Count, Housing Rounds, Areas of Responsibility, Fence Check, Ending Count, Count & Booking, Notes), shown on the report form and printed. The entries clear by themselves 30 minutes after the shift ends.',
            'folder' => 'shift-report',
            'plugin' => '',
            'const'  => 'CCDF_SR_DIR',
            'codes'  => array(),
        ),
        'forms' => array(
            'title'  => '📑 Forms',
            'desc'   => 'Facility forms filled in on screen: add a fillable PDF in Admin Panel > 📑 Forms and the logbook reads its fields. A 📑 Forms tab on the Shift Log lists the forms each rank may use (the forms index); a filled form is saved as a filled copy and printed, downloaded or emailed.',
            'folder' => 'forms',
            'plugin' => '',
            'const'  => 'CCDF_FM_DIR',
            'codes'  => array(),
        ),
    );
}

/**
 * Which modules are on. The first time (moving from the separate plugins), a module is switched on when its
 * settings or data already exist, so an upgraded site keeps working as before; a new site starts with all off.
 */
function ccdf_module_states()
{
    $s = get_option('ccdf_modules', null);
    if (!is_array($s)) {
        $bi = get_option('ccdf_bi_db_version', false) !== false || get_option('ccdf_bi_settings', false) !== false;
        $s  = array(
            'booking_intake'  => $bi ? 1 : 0,
            'central_control' => ($bi || get_option('ccdf_cc_settings', false) !== false) ? 1 : 0,
            'rhu_roster'      => (get_option('ccdf_rr_page_id', false) !== false || get_option('ccdf_rr_access_posts', false) !== false
                || get_option('ccdf_rr_signatures', false) !== false) ? 1 : 0,
        );
        update_option('ccdf_modules', $s, true);
    }
    $out = array();
    foreach (array_keys(ccdf_modules()) as $k) {
        $out[$k] = !empty($s[$k]) ? 1 : 0;
    }
    return $out;
}

function ccdf_module_on($key)
{
    return !empty(ccdf_module_states()[$key]);
}

/** Modules actually running in this request (on, and not blocked by an old separate plugin). */
function ccdf_modules_loaded($key = null)
{
    static $loaded = array();
    if ($key !== null && func_num_args() > 1) {
        $loaded[$key] = true;
    }
    return $loaded;
}

/** Is the old separate plugin for this module still active? (Its code would clash with the built-in module.) */
function ccdf_module_old_plugin_active($key)
{
    $m = ccdf_modules()[$key];
    return defined($m['const']) && strpos(wp_normalize_path(constant($m['const'])), wp_normalize_path(CCDF_DIR)) !== 0;
}

/** Loads the modules that are on (plugins_loaded, after the logbook itself). */
function ccdf_load_modules()
{
    $blocked = array();
    foreach (ccdf_modules() as $key => $m) {
        if (!ccdf_module_on($key)) {
            continue;
        }
        if (ccdf_module_old_plugin_active($key)) {
            $blocked[$key] = $m;          // the old plugin keeps running it until it is deactivated
            continue;
        }
        $file = CCDF_DIR . 'modules/' . $m['folder'] . '/module.php';
        if (is_readable($file)) {
            require_once $file;
            ccdf_modules_loaded($key, true);
        }
    }
    if ($blocked) {
        add_action('admin_notices', function () use ($blocked) {
            if (!current_user_can('activate_plugins')) {
                return;
            }
            $names = array_unique(array_map(function ($m) { return $m['plugin']; }, $blocked));
            echo '<div class="notice notice-warning"><p><strong>CCDF Shift Logbook:</strong> the Booking Intake, Central Control and RHU Roster modules are now built in. '
                . 'Deactivate and delete the old separate plugin(s) (' . esc_html(implode(', ', array_map('dirname', $names))) . '); the built-in module takes over with the same settings and data.</p></div>';
        });
    }
    // Log entries written by a module that is now off still show as tables in the history, overview and Log Search.
    $titles = array();
    $styles = array();
    if (!isset(ccdf_modules_loaded()['booking_intake']) && !isset($blocked['booking_intake'])) {
        $titles = array_merge($titles, array('BOOKING INTAKE ADDED', 'BOOKING WATCH LOG STARTED', 'BOOKING WATCH CHECK'));
        $styles['BOOKING WATCH LOG STARTED'] = 'red';
        foreach (array('BOOKING INTAKE UPDATE', 'BOOKING INTAKE CLEARED') as $t) {
            array_push($titles, $t, $t . ' - OVER TIME LIMIT', $t . ' - TIME WARNING');
            $styles[$t . ' - OVER TIME LIMIT'] = 'red';
            $styles[$t . ' - TIME WARNING']    = 'yellow';
        }
    }
    if (!isset(ccdf_modules_loaded()['central_control']) && !isset($blocked['central_control'])) {
        $titles = array_merge($titles, array('STOP MOVEMENT', 'COUNT TIME', 'FENCE CHECK STARTED', 'FENCE CHECK COMPLETED', 'FENCE CHECK COMPLETE'));
        $styles += array('STOP MOVEMENT' => 'yellow', 'COUNT TIME' => 'red', 'FENCE CHECK STARTED' => 'yellow');
    }
    if ($titles) {
        add_filter('ccdf_log_block_titles', function ($t) use ($titles) { return array_merge($t, $titles); });
        add_filter('ccdf_log_block_styles', function ($s) use ($styles) { return array_merge($s, $styles); });
    }
    // Pages of modules that are off show a short note instead of the raw shortcode.
    foreach (ccdf_modules() as $key => $m) {
        if (isset(ccdf_modules_loaded()[$key]) || isset($blocked[$key])) {
            continue;
        }
        foreach ($m['codes'] as $tag) {
            if (!shortcode_exists($tag)) {
                add_shortcode($tag, function () use ($m) {
                    return '<div class="ccdf-module-off" style="padding:16px;border:1px solid #cbd5e1;border-radius:8px;">'
                        . esc_html(wp_strip_all_tags($m['title'])) . ' is turned off. A site administrator can turn it on in the logbook\'s Admin Panel &gt; Modules.</div>';
                });
            }
        }
    }
}
add_action('plugins_loaded', 'ccdf_load_modules', 20);

// ---------------------------------------------------------------- Admin Panel > Modules
add_filter('ccdf_admin_sections', function ($sections) {
    // First in the add-on list so it sits above the module sections.
    return array('modules' => array(
        'label'  => '🧩 Modules',
        'render' => 'ccdf_modules_render',
        'save'   => 'ccdf_modules_save',
    )) + $sections;
}, 1);

function ccdf_modules_save()
{
    if (!ccdf_can_settings()) {
        return 'Only a site administrator or logbook Admin can turn modules on or off.';
    }
    $before = ccdf_module_states();
    $new    = array();
    foreach (array_keys(ccdf_modules()) as $k) {
        $new[$k] = !empty($_POST['module'][$k]) ? 1 : 0;
    }
    update_option('ccdf_modules', $new, true);
    if ($before !== $new) {
        ccdf_audit('modules_changed', 'settings', null, array('before' => $before, 'after' => $new));
    }
    return true;
}

function ccdf_modules_render()
{
    $states = ccdf_module_states();
    ?>
    <div class="card">
      <h3>🧩 Modules</h3>
      <p class="muted">Turn the logbook's modules on or off. A module that is off does not load at all: its buttons, pop-ups, pages and settings section disappear. Its settings and data are kept, so turning it back on brings everything back as it was. Site administrators and logbook Admins can change this.</p>
      <form method="post" action="<?php echo esc_url(CCDF_Admin::url(array('ccdf_s' => 'modules'))); ?>" class="addon-settings">
        <?php CCDF_Admin::hidden('modules', 'save'); ?>
        <style>.ccdf .mod-list{display:grid;gap:10px;margin:10px 0 16px}.ccdf .mod-row{display:flex;gap:14px;align-items:flex-start;padding:12px 14px;border:1px solid var(--border);border-radius:8px}.ccdf .mod-row strong{font-size:1.05rem}.ccdf .mod-row p{margin:4px 0 0}.ccdf .mod-switch{position:relative;flex:0 0 52px;height:28px;margin-top:2px}.ccdf .mod-switch input{opacity:0;width:0;height:0;position:absolute}.ccdf .mod-switch span{position:absolute;inset:0;background:var(--subtle-2,#cbd5e1);border-radius:999px;transition:background .15s;cursor:pointer}.ccdf .mod-switch span::after{content:"";position:absolute;left:3px;top:3px;width:22px;height:22px;border-radius:50%;background:#fff;box-shadow:0 1px 2px rgba(0,0,0,.3);transition:transform .15s}.ccdf .mod-switch input:checked+span{background:#16a34a}.ccdf .mod-switch input:checked+span::after{transform:translateX(24px)}.ccdf .mod-switch input:focus-visible+span{outline:2px solid var(--primary);outline-offset:2px}.ccdf .mod-state{font-size:.85rem;font-weight:700}</style>
        <div class="mod-list">
          <?php foreach (ccdf_modules() as $key => $m):
              $on = !empty($states[$key]);
              $old = $on && ccdf_module_old_plugin_active($key); ?>
            <label class="mod-row">
              <span class="mod-switch"><input type="checkbox" name="module[<?php echo esc_attr($key); ?>]" value="1"<?php checked($on); ?>><span></span></span>
              <span>
                <strong><?php echo esc_html($m['title']); ?></strong>
                <span class="mod-state" style="color:<?php echo $old ? '#b45309' : ($on ? '#16a34a' : 'var(--text-muted)'); ?>;"> — <?php echo $old ? 'On (still run by the old separate plugin: deactivate and delete it)' : ($on ? 'On' : 'Off'); ?></span>
                <p class="muted"><?php echo esc_html($m['desc']); ?></p>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
        <button type="submit">💾 Save modules</button>
      </form>
    </div>
    <?php
}
