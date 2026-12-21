<?php
/**
 * Module: End of Shift Report.
 * A "📄 End of Shift Report" tab on the Shift Log for the users chosen in its settings. The report is filled in stages
 * (Beginning Count, Housing Rounds, Areas of Responsibility, Fence Check, Ending Count, Count & Booking, Notes),
 * shown on the End of Shift Report form and printed. The data is kept for the shift only: it clears by itself
 * 30 minutes after the shift ends.
 */
if (!defined('ABSPATH')) {
    exit;
}

define('CCDF_SR_DIR', plugin_dir_path(__FILE__));
define('CCDF_SR_URL', plugin_dir_url(__FILE__));

require_once CCDF_SR_DIR . 'includes/shift-report.php';
CCDF_SR::init();
