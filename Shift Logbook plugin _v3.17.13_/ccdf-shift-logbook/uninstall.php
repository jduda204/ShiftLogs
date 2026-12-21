<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Log data is kept unless "Delete all logbook tables and data" was turned on in Admin Panel > Settings.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

wp_clear_scheduled_hook('ccdf_daily_backup');
wp_clear_scheduled_hook('ccdf_sr_sweep');
wp_clear_scheduled_hook('ccdf_fm_sweep');
// Shift Report entries are kept only for their shift: always removed.
global $wpdb;
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ccdf\\_sr\\_2%'");

$ccdf_opts = (array) get_option('ccdf_options', array());
if (empty($ccdf_opts['delete_on_uninstall'])) {
    return;
}

global $wpdb;
$ccdf_prefix = preg_replace('/[^A-Za-z0-9_]/', '', defined('CCDF_TABLE_PREFIX') ? CCDF_TABLE_PREFIX : 'sl_');
// Children first because of foreign keys.
// Module tables (Booking Intake).
foreach (array('booking_intake', 'booking_cells', 'log_attachments', 'unit_logs_archive', 'form_submissions') as $ccdf_t) {
    $wpdb->query('DROP TABLE IF EXISTS `' . $ccdf_prefix . $ccdf_t . '`'); // phpcs:ignore WordPress.DB
}
foreach (array('unit_logs', 'admin_audit_log', 'quick_actions', 'log_categories', 'post', 'post_categories', 'shift_cards', 'settings', 'users') as $ccdf_t) {
    $wpdb->query('DROP TABLE IF EXISTS `' . $ccdf_prefix . $ccdf_t . '`'); // phpcs:ignore WordPress.DB
}
delete_option('ccdf_options');
delete_option('ccdf_db_version');
delete_option('ccdf_backup');
delete_option('ccdf_backup_status');
delete_option('ccdf_rank_access');
delete_option('ccdf_help_rewrite');
delete_option('ccdf_archive_years');
delete_metadata('user', 0, 'ccdf_rank_default_pending', '', true);
// Module settings (Booking Intake, Central Control, RHU Roster) and the module switches.
foreach (array('ccdf_modules', 'ccdf_bi_settings', 'ccdf_bi_db_version', 'ccdf_bi_schema_error', 'ccdf_bi_cells_list', 'ccdf_bi_cells_mode', 'ccdf_bi_cells_error',
    'ccdf_bi_cells_migrated', 'ccdf_bi_board_split', 'ccdf_cc_settings', 'ccdf_cc_fence', 'ccdf_rr_access_posts', 'ccdf_rr_page_id', 'ccdf_rr_shift_repair', 'ccdf_rr_signatures', 'ccdf_rhu_cells', 'ccdf_rr_change_reasons', 'ccdf_sr_settings', 'ccdf_fm_forms', 'ccdf_fm_db_version', 'ccdf_fm_settings', 'ccdf_fm_sections') as $ccdf_o) {
    delete_option($ccdf_o);
}
// Backup files in wp-content/uploads/ccdf-backups/ and form files in wp-content/uploads/ccdf-forms/ are kept on purpose (delete those folders by hand if wanted).
delete_metadata('user', 0, 'ccdf_theme', '', true);
$wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'ccdf\\_fm\\_draft\\_%'");
$wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key = 'ccdf_fm_default_section'");
