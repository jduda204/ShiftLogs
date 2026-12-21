<?php
/**
 * Module: Central Control (formerly part of the "CCDF Booking Intake" plugin).
 * STOP MOVEMENT / COUNT TIME pop-ups and the fence check button on the Shift Log of Central Control posts.
 */
if (!defined('ABSPATH')) {
    exit;
}

define('CCDF_CC_DIR', plugin_dir_path(__FILE__));
define('CCDF_CC_URL', plugin_dir_url(__FILE__));

require_once CCDF_CC_DIR . 'includes/central.php';
CCDF_CC::init();
