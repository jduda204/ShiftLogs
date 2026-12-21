<?php
/**
 * Module: Forms.
 * Facility forms (fillable PDFs) are added in Admin Panel > 📑 Forms. The logbook reads each form's fields, and the
 * "📑 Forms" tab on the Shift Log lists them (the forms index) for the ranks chosen per form. A form is filled in on
 * screen and turned back into the PDF, then saved (a filled copy is kept), printed, downloaded or emailed.
 */
if (!defined('ABSPATH')) {
    exit;
}

define('CCDF_FM_DIR', plugin_dir_path(__FILE__));
define('CCDF_FM_URL', plugin_dir_url(__FILE__));

require_once CCDF_FM_DIR . 'includes/forms.php';
CCDF_FM::init();
