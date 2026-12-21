<?php
/**
 * Booking Intake module: the "➕ BOOKING INTAKE" button on the Shift Log Entry screen (posts chosen in
 * Admin Panel > Booking Intake). It opens a pop-up with the intake board's add form and posts to booking-intake/add.
 * The post list is stored in the ccdf_cc_settings option ("intake_posts"), where it has always been kept.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Posts with the ➕ BOOKING INTAKE pop-up button. */
function ccdf_bi_quick_posts()
{
    $cc = (array) get_option('ccdf_cc_settings', array());
    return array_values(array_filter(array_map('strval', (array) ($cc['intake_posts'] ?? array()))));
}

/** Saves the posts with the ➕ BOOKING INTAKE pop-up button. */
function ccdf_bi_set_quick_posts(array $posts)
{
    $cc = (array) get_option('ccdf_cc_settings', array());
    $cc['intake_posts'] = array_values(array_unique(array_filter(array_map('strval', $posts))));
    update_option('ccdf_cc_settings', $cc, false);
}

/** Can add a person from the pop-up (working one of those posts; WordPress Administrators always). */
function ccdf_bi_can_quick_intake()
{
    $c = CCDF_Auth::ctx();
    return $c['status'] === 'ok' && empty($c['is_external']) && ccdf_bi_quick_posts() && function_exists('ccdf_user_on_posts') && ccdf_user_on_posts(ccdf_bi_quick_posts());
}

class CCDF_BI_Quick
{
    public static function init()
    {
        add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'register_assets'), 6);
        add_filter('ccdf_standalone_styles', function ($h) {
            $h[] = 'ccdf-bi-quick';
            return $h;
        });
        add_filter('ccdf_standalone_scripts', function ($h) {
            $h[] = 'ccdf-bi-quick';
            return $h;
        });
        add_action('ccdf_app_quick_buttons', array(__CLASS__, 'button'), 12);
        add_action('ccdf_app_enqueue', array(__CLASS__, 'enqueue'));
    }

    public static function register_assets()
    {
        wp_register_style('ccdf-bi-quick', CCDF_BI_URL . 'assets/bi-quick.css', array('ccdf'), CCDF_BI_VERSION);
        wp_register_script('ccdf-bi-quick', CCDF_BI_URL . 'assets/bi-quick.js', array('ccdf-app'), CCDF_BI_VERSION, true);
    }

    public static function button()
    {
        if (!ccdf_bi_quick_posts()) {
            return;
        }
        echo '<button type="button" id="btn-quick-intake" data-posts="' . esc_attr(wp_json_encode(ccdf_bi_quick_posts())) . '" class="quick-btn colored hidden" style="'
            . esc_attr(ccdf_qa_style('#1e40af')) . '" title="Add a person to the Booking Intake board"><span class="qi-plus" aria-hidden="true">+</span> BOOKING INTAKE</button>';
    }

    public static function enqueue()
    {
        if (!ccdf_bi_quick_posts()) {
            return;
        }
        if (!wp_script_is('ccdf-bi-quick', 'registered')) {
            self::register_assets();
        }
        wp_enqueue_script('ccdf-bi-quick');
        wp_enqueue_style('ccdf-bi-quick');
        // The same fields as the add form on the intake board.
        wp_add_inline_script('ccdf-bi-quick', 'window.CCDF_BI_QUICK = ' . wp_json_encode(array(
            'posts'       => ccdf_bi_quick_posts(),
            'cells'       => array_map(function ($c) { return array('id' => (int) $c->id, 'name' => (string) $c->name); }, ccdf_bi_cells(true)),
            'cellDefault' => ccdf_bi_cell_default_id(),
            'types'       => ccdf_bi_type_options(),
            'post'        => ccdf_bi_booking_post(),
        )) . ';', 'before');
    }
}
