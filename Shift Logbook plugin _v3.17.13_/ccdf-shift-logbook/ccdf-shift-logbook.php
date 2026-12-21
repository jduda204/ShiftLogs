<?php
/**
 * Plugin Name:       CCDF Shift Logbook
 * Description:       Electronic shift/unit logbook: officer log entry, post history, facility overview, and an administration panel (shift cards, posts, categories, quick actions, users, log search with void/restore, audit log). Use the [ccdf_logbook] shortcode on a page. Built-in modules, switched on and off in Admin Panel > Modules: Booking Intake, Central Control and RHU Roster (these replace the separate CCDF Booking Intake and CCDF RHU Roster plugins).
 * Version:           3.17.13
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Jim Duda
 * License:           GPL-2.0-or-later
 * Text Domain:       ccdf-logbook
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CCDF_VERSION', '3.17.13');
define('CCDF_DB_VERSION', 9);
define('CCDF_FILE', __FILE__);
define('CCDF_DIR', plugin_dir_path(__FILE__));
define('CCDF_URL', plugin_dir_url(__FILE__));

/*
 * Table prefix for the logbook tables. Defaults to "sl_" so the plugin uses the tables the
 * standalone app already created (sl_unit_logs, sl_users, ...). Override in wp-config.php with
 *   define('CCDF_TABLE_PREFIX', 'something_');
 */
if (!defined('CCDF_TABLE_PREFIX')) {
    define('CCDF_TABLE_PREFIX', 'sl_');
}

const CCDF_LATE_CATEGORY    = 'LATE ENTRY';
const CCDF_RHU_CATEGORY     = 'RHU';
const CCDF_PREA_CATEGORY    = 'PREA ROUNDS';
const CCDF_DEFAULT_CATEGORY = 'Routine';
const CCDF_TIME_REGEX    = '/^([01]\d|2[0-3])[0-5]\d$/';           // HHMM
const CCDF_PREA_REGEX    = '/^\s*prea\s*rounds?\s*$/i';
const CCDF_SOS_REGEX     = '/^\s*start\s*of\s*shift\s*$/i';
const CCDF_COUNT_REGEX   = '/^\s*count\s*complete\s*$/i';

// PHP 7.4 polyfill (WordPress 5.9+ ships one too).
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle)
    {
        return $needle === '' || substr((string) $haystack, -strlen($needle)) === (string) $needle;
    }
}

require_once CCDF_DIR . 'includes/class-ccdf-db.php';
require_once CCDF_DIR . 'includes/class-ccdf-settings.php';
require_once CCDF_DIR . 'includes/functions.php';
require_once CCDF_DIR . 'includes/class-ccdf-auth.php';
require_once CCDF_DIR . 'includes/class-ccdf-rest.php';
require_once CCDF_DIR . 'includes/class-ccdf-frontend.php';
require_once CCDF_DIR . 'includes/class-ccdf-admin.php';
require_once CCDF_DIR . 'includes/class-ccdf-backup.php';
require_once CCDF_DIR . 'includes/class-ccdf-updater.php';
CCDF_Updater::init();
require_once CCDF_DIR . 'includes/class-ccdf-plugin-update.php';
require_once CCDF_DIR . 'includes/class-ccdf-attachments.php';
CCDF_Attachments::init();
require_once CCDF_DIR . 'includes/modules.php';          // Booking Intake, Central Control, RHU Roster (Admin Panel > Modules)

register_activation_hook(__FILE__, array('CCDF_DB', 'activate'));
register_deactivation_hook(__FILE__, array('CCDF_Backup', 'unschedule'));

add_action('plugins_loaded', array('CCDF_DB', 'maybe_upgrade'));
add_action('plugins_loaded', array('CCDF_Auth', 'init'));
add_action('rest_api_init', array('CCDF_REST', 'register_routes'));
// Another plugin that restricts the REST API must not lock signed-in logbook users out of the logbook's own routes.
add_filter('rest_authentication_errors', array('CCDF_REST', 'allow_own_routes'), PHP_INT_MAX);

// Help button: the Help PDF (Admin Panel > Settings), sent to open in the browser's PDF viewer, not as a download.
function ccdf_serve_help()
{
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(CCDF_Settings::help_url() ?: home_url('/')));
        exit;
    }
    $id   = CCDF_Settings::opt('help_source') === 'media' ? CCDF_Settings::help_media_id() : 0;
    $file = $id ? (string) get_attached_file($id) : '';
    if ($file === '' || !is_readable($file)) {
        wp_die(esc_html__('No help document has been set up yet.', 'ccdf-logbook'), esc_html__('Help', 'ccdf-logbook'), array('response' => 404));
    }
    $name = sanitize_file_name(basename($file));
    while (ob_get_level()) {
        ob_end_clean();
    }
    nocache_headers();
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('Content-Length: ' . filesize($file));
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}
add_action('wp_ajax_ccdf_help', 'ccdf_serve_help');
add_action('wp_ajax_nopriv_ccdf_help', 'ccdf_serve_help');
// The Help PDF also answers at /ccdf-help/<file name>.pdf, so the browser's PDF viewer shows the file's name.
add_action('init', function () {
    add_rewrite_rule('^ccdf-help/[^/]+\.pdf$', 'index.php?ccdf_help=1', 'top');
    if (get_option('ccdf_help_rewrite') !== '1') {
        flush_rewrite_rules(false);
        update_option('ccdf_help_rewrite', '1', true);
    }
}, 20);
add_filter('query_vars', function ($vars) {
    $vars[] = 'ccdf_help';
    return $vars;
});
add_action('parse_request', function ($wp) {
    if (!empty($wp->query_vars['ccdf_help'])) {
        ccdf_serve_help();
    }
});

// Civilian rank -> Subscriber role (and back): whenever the rank field is saved, by any plugin or screen,
// and at each sign-in (in case it was changed directly in the database).
$ccdf_rank_changed = function ($meta_id, $user_id, $meta_key) {
    if (function_exists('ccdf_rank_meta_keys') && in_array($meta_key, ccdf_rank_meta_keys(), true)) {
        ccdf_sync_civilian_role($user_id);
        ccdf_apply_rank_default($user_id);     // only for a new account still waiting for its rank's default
    }
};
add_action('added_user_meta', $ccdf_rank_changed, 20, 3);
add_action('updated_user_meta', $ccdf_rank_changed, 20, 3);
add_action('deleted_user_meta', function ($meta_ids, $user_id, $meta_key) use ($ccdf_rank_changed) {
    $ccdf_rank_changed(0, $user_id, $meta_key);
}, 20, 3);
add_action('wp_login', function ($login, $user) {
    if ($user instanceof WP_User) {
        ccdf_sync_civilian_role($user->ID);
    }
}, 20, 2);

// How long a sign-in lasts (Admin Panel > Settings > Keep users signed in). 0 = WordPress default.
add_filter('auth_cookie_expiration', function ($length, $user_id = 0, $remember = false) {
    $h = (int) CCDF_Settings::opt('stay_signed_in_hours');
    return $h > 0 ? $h * HOUR_IN_SECONDS : $length;
}, 20, 3);
// With a sign-in length set, the sign-in also survives closing the browser ("Remember Me" always on).
add_action('login_init', function () {
    if ((int) CCDF_Settings::opt('stay_signed_in_hours') > 0 && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !empty($_POST['log'])) {
        $_POST['rememberme'] = 'forever';
    }
});
// A fresh REST token for pages that stayed open for hours (locked or sleeping computer). Uses the
// sign-in cookie only, so it still works after the page's own token has expired.
add_action('wp_ajax_ccdf_nonce', function () {
    nocache_headers();
    wp_send_json(array('success' => true, 'nonce' => wp_create_nonce('wp_rest'), 'serverMs' => (int) round(microtime(true) * 1000)));
});
add_action('wp_ajax_nopriv_ccdf_nonce', function () {
    nocache_headers();
    wp_send_json(array('success' => false, 'loggedOut' => true), 401);
});
// Logbook data must never come from a page / host cache (LiteSpeed, Cloudflare, Varnish, ...).
add_filter('rest_pre_dispatch', function ($result, $server, $request) {
    if (strpos((string) $request->get_route(), '/ccdf/v1') === 0) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        do_action('litespeed_control_set_nocache', 'ccdf logbook data');
    }
    return $result;
}, 10, 3);
add_filter('rest_post_dispatch', function ($response, $server, $request) {
    if (strpos((string) $request->get_route(), '/ccdf/v1') === 0 && $response instanceof WP_REST_Response) {
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->header('Pragma', 'no-cache');
        $response->header('Expires', '0');
    }
    return $response;
}, 10, 3);
add_action('init', array('CCDF_Frontend', 'init'));
// Forget the officer's active post at log out (it is set again when the Shift Log setup is confirmed or restored).
add_action('wp_logout', function ($uid = 0) {
    $uid = $uid ? (int) $uid : get_current_user_id();
    if ($uid) {
        delete_user_meta($uid, 'ccdf_active_post');
        delete_user_meta($uid, 'ccdf_active_post_at');
        delete_user_meta($uid, 'ccdf_active_shift_id');
    }
});
add_action('init', array('CCDF_Admin', 'init'));
CCDF_Backup::init();

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=ccdf-logbook')) . '">' . esc_html__('Admin Panel', 'ccdf-logbook') . '</a>');
    return $links;
});
