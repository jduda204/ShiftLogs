<?php
/**
 * Module: RHU Roster (formerly the separate "CCDF RHU Roster" plugin).
 * The RHU Roster page ([ccdf_rhu_roster]) and the RHU ROSTER button on the RHU post's Shift Log Entry screen.
 */
if (!defined('ABSPATH')) {
    exit;
}

define('CCDF_RR_VERSION', CCDF_VERSION);
define('CCDF_RR_DIR', plugin_dir_path(__FILE__));
define('CCDF_RR_URL', plugin_dir_url(__FILE__));

require_once CCDF_RR_DIR . 'includes/roster.php';
require_once CCDF_RR_DIR . 'includes/class-ccdf-rr-plugin.php';

// One-time repair of roster entries saved on the twin shift card (A instead of C, B instead of D).
if (!get_option('ccdf_rr_shift_repair') && function_exists('ccdf_fix_twin_shift_cards')) {
    $ccdf_n = ccdf_fix_twin_shift_cards(CCDF_RHU_CATEGORY, array('RHU ROSTER UPDATE', 'RHU RELEASE'));
    update_option('ccdf_rr_shift_repair', 1, false);
    if ($ccdf_n && function_exists('ccdf_audit')) {
        ccdf_audit('rhu_roster_shift_repair', 'log_entry', null, array('entries_fixed' => $ccdf_n));
    }
    unset($ccdf_n);
}

CCDF_RR_Plugin::init();
