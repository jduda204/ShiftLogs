<?php
/**
 * Module: Booking Intake (formerly the separate "CCDF Booking Intake" plugin).
 * The live intake board ([ccdf_booking_intake]), the 📋 and ➕ BOOKING INTAKE buttons on the Shift Log Entry screen.
 */
if (!defined('ABSPATH')) {
    exit;
}

define('CCDF_BI_VERSION', CCDF_VERSION);
define('CCDF_BI_DB_VERSION', 9);
define('CCDF_BI_DIR', plugin_dir_path(__FILE__));
define('CCDF_BI_URL', plugin_dir_url(__FILE__));

require_once CCDF_BI_DIR . 'includes/intake.php';
require_once CCDF_BI_DIR . 'includes/class-ccdf-bi-plugin.php';
require_once CCDF_BI_DIR . 'includes/quick-intake.php';

// Set up / update the tables. If an update could not finish (see Admin Panel > Booking Intake), retry every 10 minutes.
if ((int) get_option('ccdf_bi_db_version', 0) < CCDF_BI_DB_VERSION && !get_transient('ccdf_bi_schema_retry')) {
    ccdf_bi_install();
}

// The 📋 board button follows its own post list. Posts that had the ➕ pop-up were once hidden from the board
// automatically; uncheck them from the board list once so nothing changes on screen.
if (!get_option('ccdf_bi_board_split')) {
    $ccdf_bi = (array) get_option('ccdf_bi_settings', array());
    $ccdf_cc = (array) get_option('ccdf_cc_settings', array());
    if (!empty($ccdf_bi['access_posts']) && !empty($ccdf_cc['intake_posts'])) {
        $ccdf_left = array_values(array_diff((array) $ccdf_bi['access_posts'], (array) $ccdf_cc['intake_posts']));
        if ($ccdf_left) {
            $ccdf_bi['access_posts'] = $ccdf_left;
            update_option('ccdf_bi_settings', $ccdf_bi, false);
        }
    }
    update_option('ccdf_bi_board_split', 1, false);
    unset($ccdf_bi, $ccdf_cc, $ccdf_left);
}

CCDF_BI_Plugin::init();
CCDF_BI_Quick::init();
