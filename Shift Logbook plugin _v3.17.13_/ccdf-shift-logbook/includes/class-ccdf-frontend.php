<?php
/**
 * Front end: [ccdf_logbook] (officer app) and [ccdf_logbook_admin] (admin panel on a page).
 *
 * Display modes (Admin Panel > Settings):
 *  - standalone (default): a page holding one of the shortcodes is served as a full-window app
 *    without the site theme, like the original index.php.
 *  - theme: the shortcode renders inside the site theme.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Frontend
{
    private static $standalone = false;

    public static function init()
    {
        add_shortcode('ccdf_logbook', array(__CLASS__, 'shortcode_app'));
        add_shortcode('ccdf_logbook_admin', array(__CLASS__, 'shortcode_admin'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'register_assets'), 5);
        add_action('admin_enqueue_scripts', array(__CLASS__, 'register_assets'), 5);
        add_action('template_redirect', array(__CLASS__, 'template_redirect'), 1);
        add_filter('template_include', array(__CLASS__, 'template_include'), 99);
        add_filter('body_class', function ($c) {
            if (self::page_shortcode()) {
                $c[] = 'ccdf-print-scope';
            }
            return $c;
        });
    }

    public static function register_assets()
    {
        wp_register_style('ccdf', CCDF_URL . 'assets/css/ccdf.css', array(), CCDF_VERSION);
        wp_register_script('ccdf-app', CCDF_URL . 'assets/js/app.js', array(), CCDF_VERSION, true);
        wp_register_script('ccdf-admin', CCDF_URL . 'assets/js/admin.js', array(), CCDF_VERSION, true);
    }

    /** Which logbook shortcode the current singular page contains ('' if none). */
    public static function page_shortcode()
    {
        static $found = null;
        if ($found !== null) {
            return $found;
        }
        $found = '';
        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof WP_Post) {
                // Elementor keeps its layout in post meta; search it too.
                $text = $post->post_content . ' ' . str_replace('\\/', '/', (string) get_post_meta($post->ID, '_elementor_data', true));
                if (strpos($text, '[ccdf_logbook_admin') !== false) {
                    $found = 'ccdf_logbook_admin';
                } elseif (preg_match('/\[ccdf_logbook[\s\]]/', $text)) {
                    $found = 'ccdf_logbook';
                } else {
                    // Add-on modules with their own page (e.g. [ccdf_rhu_roster]) get the same treatment:
                    // login required, never cached, full-window display.
                    foreach (self::addon_shortcodes() as $tag) {
                        if (preg_match('/\[' . preg_quote($tag, '/') . '[\s\]]/', $text)) {
                            $found = $tag;
                            break;
                        }
                    }
                }
            }
        }
        return $found;
    }

    /** Shortcode tags of add-on module pages (filter: ccdf_page_shortcodes). */
    public static function addon_shortcodes()
    {
        return array_values(array_filter(array_map('strval', (array) apply_filters('ccdf_page_shortcodes', array())), function ($t) {
            return (bool) preg_match('/^[a-z0-9_]+$/', $t);
        }));
    }

    public static function template_redirect()
    {
        $sc = self::page_shortcode();
        if ($sc === '') {
            return;
        }
        // Personal, live data: never let a page cache store it.
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
        self::start_slot_buffer();

        if (!is_user_logged_in()) {
            auth_redirect();
            exit;
        }
        if ($sc === 'ccdf_logbook_admin') {
            CCDF_Admin::set_base_url(get_permalink(get_queried_object_id()));
            CCDF_Admin::handle_request();     // POST actions, CSV exports (exit on handled)
        }
    }

    /**
     * True while a page builder is editing or previewing the page (Elementor, Beaver Builder, Divi,
     * Bricks, Oxygen, WPBakery, Customizer). Builders need the theme's own template - one that calls
     * the_content() and wp_head()/wp_footer() - so the logbook must not take over the page then.
     */
    public static function builder_request()
    {
        $flags = array('elementor-preview', 'fl_builder', 'et_fb', 'bricks', 'ct_builder', 'vc_editable', 'vc_action', 'brizy-edit-iframe', 'tve');
        foreach ($flags as $f) {
            if (isset($_GET[$f])) {
                return true;
            }
        }
        if (function_exists('is_customize_preview') && is_customize_preview()) {
            return true;
        }
        if (class_exists('\\Elementor\\Plugin') && isset(\Elementor\Plugin::$instance->preview)
            && method_exists(\Elementor\Plugin::$instance->preview, 'is_preview_mode') && \Elementor\Plugin::$instance->preview->is_preview_mode()) {
            return true;
        }
        return (bool) apply_filters('ccdf_is_builder_request', false);
    }

    /**
     * True when the page layout is built with a page builder. Its design (and the builder's CSS)
     * only renders through the theme template, so such pages always use the theme layout; use the
     * builder's own full-width / canvas page template for a full-window look.
     */
    public static function is_builder_page($post_id)
    {
        $post_id = (int) $post_id;
        $built = get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder'
            || get_post_meta($post_id, '_fl_builder_enabled', true)
            || get_post_meta($post_id, '_et_pb_use_builder', true) === 'on'
            || get_post_meta($post_id, '_bricks_editor_mode', true) === 'bricks'
            || get_post_meta($post_id, 'ct_builder_shortcodes', true);
        return (bool) apply_filters('ccdf_is_builder_page', $built, $post_id);
    }

    // ------------------------------------------------------------------ wpautop-proof output
    /*
     * Some themes / page builders (e.g. Astra + Elementor's Shortcode widget) run wpautop over the
     * content AFTER shortcodes are expanded, which inserts <p> and <br> tags into the logbook
     * markup and breaks the layout. On logbook pages the shortcode therefore returns a short
     * placeholder, and the real markup is swapped in from an output buffer right before the page
     * is sent - after every content filter has run. Elsewhere (REST/AJAX previews) the markup is
     * returned directly.
     */
    private static $buffering = false;
    private static $slots = array();

    private static function start_slot_buffer()
    {
        if (self::$buffering || (defined('REST_REQUEST') && REST_REQUEST) || wp_doing_ajax()) {
            return;
        }
        self::$buffering = true;
        ob_start(array(__CLASS__, 'fill_slots'));
    }

    /** Protects shortcode output from wpautop/builders (public so add-on pages can use it). */
    public static function slot($html)
    {
        if (!self::$buffering) {
            return $html;
        }
        $n = count(self::$slots);
        self::$slots[$n] = $html;
        return 'CCDFSLOT' . $n . 'X';
    }

    public static function fill_slots($buffer)
    {
        if (!self::$slots || strpos($buffer, 'CCDFSLOT') === false) {
            return $buffer;
        }
        return preg_replace_callback(
            '#(?:<p>\s*)?CCDFSLOT(\d+)X(?:\s*(?:<br\s*/?>\s*)?</p>)?#',
            function ($m) {
                return self::$slots[(int) $m[1]] ?? '';
            },
            $buffer
        );
    }

    public static function template_include($template)
    {
        if (self::builder_request() || self::is_builder_page(get_queried_object_id())) {
            return $template;
        }
        if (self::page_shortcode() !== '' && CCDF_Settings::opt('display_mode') !== 'theme') {
            self::$standalone = true;
            return CCDF_DIR . 'templates/standalone.php';
        }
        return $template;
    }

    public static function is_standalone()
    {
        return self::$standalone;
    }

    /** Truthy shortcode attribute value? (yes/true/1/on) */
    private static function att_bool($v)
    {
        return in_array(strtolower(trim((string) $v)), array('1', 'yes', 'true', 'on', 'show'), true);
    }

    /**
     * Whether the full-window page shows the site header (menu) and/or footer.
     * Defaults come from Admin Panel > Settings; a page can override them with shortcode
     * attributes, e.g. [ccdf_logbook header="yes" footer="no"].
     * Returns array('header' => bool, 'footer' => bool).
     */
    public static function page_chrome()
    {
        $out = array(
            'header' => (int) CCDF_Settings::opt('show_header') === 1,
            'footer' => (int) CCDF_Settings::opt('show_footer') === 1,
        );
        $post = get_queried_object();
        if ($post instanceof WP_Post && preg_match('/' . get_shortcode_regex(array_merge(array('ccdf_logbook', 'ccdf_logbook_admin'), self::addon_shortcodes())) . '/s', $post->post_content, $m)) {
            $atts = shortcode_parse_atts($m[3]);
            if (is_array($atts)) {
                foreach (array('header', 'footer') as $k) {
                    if (isset($atts[$k])) {
                        $out[$k] = self::att_bool($atts[$k]);
                    }
                }
            }
        }
        return $out;
    }

    /** Styles + accent + theme; returns the data-theme value for the wrapper. */
    public static function enqueue_base()
    {
        if (!wp_style_is('ccdf', 'registered')) {
            self::register_assets();
        }
        wp_enqueue_style('ccdf');
        wp_add_inline_style('ccdf', CCDF_Settings::accent_css());
        return CCDF_Settings::effective_theme();
    }

    /** URL of the Admin Panel for the "Admin Panel" button. */
    public static function admin_panel_url()
    {
        $pid = (int) CCDF_Settings::opt('admin_page_id');
        if ($pid && get_post_status($pid) === 'publish') {
            return get_permalink($pid);
        }
        return admin_url('admin.php?page=ccdf-logbook');
    }

    public static function logbook_url()
    {
        $pid = (int) CCDF_Settings::opt('logbook_page_id');
        if ($pid && get_post_status($pid) === 'publish') {
            return get_permalink($pid);
        }
        return home_url('/');
    }

    private static function notice($message, $show_login = false)
    {
        $theme = self::enqueue_base();
        $html  = '<div class="ccdf" data-theme="' . esc_attr($theme) . '"><div class="card notice-card"><h3>' . esc_html__('CCDF Shift Logbook', 'ccdf-logbook') . '</h3><p>' . esc_html($message) . '</p>';
        if ($show_login) {
            $html .= '<p><a class="btn" href="' . esc_url(wp_login_url(get_permalink())) . '">' . esc_html__('Log in', 'ccdf-logbook') . '</a></p>';
        } elseif (is_user_logged_in()) {
            $html .= '<p><a class="btn btn-secondary" href="' . esc_url(wp_logout_url(home_url())) . '">' . esc_html__('Log out', 'ccdf-logbook') . '</a></p>';
        }
        return $html . '</div></div>';
    }

    // ------------------------------------------------------------------ [ccdf_logbook]
    public static function shortcode_app($atts = array())
    {
        global $wpdb;
        if (!is_user_logged_in()) {
            return self::notice(__('Please log in to use the shift logbook.', 'ccdf-logbook'), true);
        }
        $c = CCDF_Auth::ctx(true);
        if ($c['status'] !== 'ok') {
            return self::notice(CCDF_Auth::message($c));
        }

        // Remember where the logbook lives (for the Admin Panel's "Back to Logbook" link).
        $pid = get_the_ID();
        if ($pid && (int) CCDF_Settings::opt('logbook_page_id') !== (int) $pid && get_post_status($pid) === 'publish') {
            CCDF_Settings::update_opts(array('logbook_page_id' => (int) $pid));
        }

        $T = array();
        foreach (CCDF_DB::TABLES as $n) {
            $T[$n] = CCDF_DB::t($n);
        }
        $view_only = $c['is_external'];
        $is_sup    = $c['is_supervisor'];

        $shift_cards    = $wpdb->get_results("SELECT id, name, start_time, end_time FROM `{$T['shift_cards']}` WHERE is_active = 1 ORDER BY sort_order ASC, name ASC");
        // Only supervisors can change the Category list; for everyone else it shows what the buttons set.
        $log_categories = $wpdb->get_results("SELECT category_name FROM `{$T['log_categories']}` WHERE is_active = 1 ORDER BY sort_order ASC, category_name ASC");
        $quick_actions  = $wpdb->get_results("SELECT button_label, category, details, placeholder, is_danger, color, post_ids FROM `{$T['quick_actions']}` WHERE is_active = 1 ORDER BY sort_order ASC, id ASC");
        // Each button carries the names of the posts it is limited to (empty = every post).
        $post_names = array();
        foreach ((array) $wpdb->get_results("SELECT id, unit_name FROM `{$T['post']}`") as $pn) {
            $post_names[(int) $pn->id] = $pn->unit_name;
        }
        foreach ($quick_actions as $qa) {
            $qa->posts = array();
            foreach (ccdf_qa_post_ids($qa->post_ids) as $pid) {
                if (isset($post_names[$pid])) {
                    $qa->posts[] = $post_names[$pid];
                }
            }
        }

        // Active posts in active (or unknown) categories, ordered by category order then post order.
        $cats = array();
        foreach ((array) $wpdb->get_results("SELECT category_name, sort_order, is_active FROM `{$T['post_categories']}`") as $pc) {
            $cats[$pc->category_name] = $pc;
        }
        $posts = array();
        foreach ((array) $wpdb->get_results("SELECT unit_name, category, sort_order FROM `{$T['post']}` WHERE is_active = 1") as $p) {
            if (isset($cats[$p->category]) && (int) $cats[$p->category]->is_active !== 1) {
                continue;
            }
            $p->cat_order = isset($cats[$p->category]) ? (int) $cats[$p->category]->sort_order : 9999;
            $posts[] = $p;
        }
        usort($posts, function ($a, $b) {
            return array($a->cat_order, $a->category, (int) $a->sort_order) <=> array($b->cat_order, $b->category, (int) $b->sort_order);
        });

        // Overview filters include inactive cards/posts/categories so old logs stay findable.
        // Shift cards and categories are also used by Previous Post History (every officer).
        $all_shift_cards = $wpdb->get_results("SELECT id, name, is_active FROM `{$T['shift_cards']}` ORDER BY sort_order ASC, name ASC");
        $all_log_cats    = $wpdb->get_results("SELECT category_name, is_active FROM `{$T['log_categories']}` ORDER BY sort_order ASC, category_name ASC");
        // Also offer every category that appears in the log (written by add-ons, renamed or deleted since).
        $have = array_map(function ($r) { return (string) $r->category_name; }, (array) $all_log_cats);
        foreach ((array) $wpdb->get_col("SELECT DISTINCT category FROM `{$T['unit_logs']}` WHERE category <> '' ORDER BY category") as $cat) {
            if (!in_array((string) $cat, $have, true)) {
                $all_log_cats[] = (object) array('category_name' => (string) $cat, 'is_active' => 1);
            }
        }
        $all_posts = array();
        if ($is_sup || $view_only) {
            $all_posts       = $wpdb->get_results("SELECT unit_name FROM `{$T['post']}` ORDER BY category ASC, sort_order ASC");
            $have = array_map(function ($r) { return (string) $r->unit_name; }, (array) $all_posts);
            foreach ((array) $wpdb->get_col("SELECT DISTINCT unit FROM `{$T['unit_logs']}` WHERE unit <> '' ORDER BY unit") as $u) {
                if (!in_array((string) $u, $have, true)) {
                    $all_posts[] = (object) array('unit_name' => (string) $u);
                }
            }
        }

        $formal = ccdf_formal_name($c['wp_user'], $c['display_name']);
        $count_labels_map = array();
        $rhu_posts = array();
        foreach ($posts as $pp) {
            if (ccdf_is_rhu_post($pp->unit_name)) {
                $rhu_posts[] = $pp->unit_name;
            }
            $cl = ccdf_count_labels($pp->unit_name);
            if ($cl) {
                $count_labels_map[$pp->unit_name] = $cl;
            }
        }
        $theme = self::enqueue_base();
        wp_enqueue_script('ccdf-app');
        wp_add_inline_script('ccdf-app', 'window.CCDF_CFG = ' . wp_json_encode(array(
            'restUrl'      => esc_url_raw(rest_url('ccdf/v1/')),
            'nonce'        => wp_create_nonce('wp_rest'),
            'ajaxUrl'      => esc_url_raw(admin_url('admin-ajax.php')),
            'loginUrl'     => esc_url_raw(wp_login_url(get_permalink() ?: home_url())),
            'userId'       => (int) $c['id'],
            'lateCategory' => CCDF_LATE_CATEGORY,
            'rhuCategory'  => CCDF_RHU_CATEGORY,
            'defaultCategory' => CCDF_DEFAULT_CATEGORY,
            'attachMax'       => CCDF_Attachments::max_bytes(),
            'attachMaxFiles'  => CCDF_Attachments::MAX_FILES,
            'attachPosts'     => CCDF_Attachments::allowed_posts(),   // null = every post
            'preaRegex'    => '^\\s*prea\\s*rounds?\\s*$',
            'sosRegex'     => '^\\s*start\\s*of\\s*shift\\s*$',
            'countRegex'   => '^\\s*count\\s*complete\\s*$',
            'userName'     => $formal,
            'countLabels'  => (object) $count_labels_map,
            // Facility clock: lets the page show the server's time even if the PC clock is wrong.
            'serverMs'     => (int) round(microtime(true) * 1000),
            'tzOffsetMin'  => (int) round(wp_timezone()->getOffset(new DateTime('now')) / 60),
            'rhuPosts'     => $rhu_posts,
            'tabOrder'     => CCDF_Settings::tab_order(),   // Admin Panel > Appearance > Tab order
            'blockTitles'  => ccdf_log_block_titles(),   // add-on log blocks shown as tables
            'blockStyles'  => (object) ccdf_log_block_styles(),   // ... with a red / yellow header
            'viewOnly'     => $view_only,
            'isSupervisor' => (bool) $is_sup,
            'facility'     => (string) CCDF_Settings::opt('facility_name'),
        )) . ';', 'before');
        /** Add-on modules enqueue their scripts here (depend on the 'ccdf-app' handle; it exposes window.CCDF_APP). */
        do_action('ccdf_app_enqueue', $c);

        $allow_theme = CCDF_Settings::theme_allow_user();
        $cur_theme   = $theme;
        $can_panel   = $c['can_panel'];
        $role_label  = $view_only ? __('View only', 'ccdf-logbook') : ($is_sup ? 'Supervisor' : $c['role']);
        $facility    = (string) CCDF_Settings::opt('facility_name');

        ob_start();
        include CCDF_DIR . 'templates/app.php';
        return self::slot(ccdf_compact_html(ob_get_clean()));
    }

    // ------------------------------------------------------------------ [ccdf_logbook_admin]
    public static function shortcode_admin($atts = array())
    {
        if (!is_user_logged_in()) {
            return self::notice(__('Please log in.', 'ccdf-logbook'), true);
        }
        $c = CCDF_Auth::ctx();
        if (!$c['can_panel']) {
            CCDF_Admin::audit_denied();
            return self::notice(__('Access Denied: the Administration Panel is limited to site administrators and logbook Admins.', 'ccdf-logbook'));
        }
        $pid = get_the_ID();
        if ($pid && (int) CCDF_Settings::opt('admin_page_id') !== (int) $pid && get_post_status($pid) === 'publish') {
            CCDF_Settings::update_opts(array('admin_page_id' => (int) $pid));
        }
        CCDF_Admin::set_base_url(get_permalink());
        return self::slot(CCDF_Admin::render(false));
    }
}
