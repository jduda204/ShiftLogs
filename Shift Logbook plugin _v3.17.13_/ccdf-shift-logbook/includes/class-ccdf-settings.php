<?php
/**
 * Settings.
 *  - Appearance (theme default / user choice / accent) lives in the logbook's own settings table,
 *    exactly as the standalone app stored it.
 *  - Plugin options (facility name, allowed domain, display mode, pages, uninstall behaviour)
 *    live in the WordPress option "ccdf_options".
 */

if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Settings
{
    private static $cache = null;

    // ---------------------------------------------------------------- plugin options
    public static function defaults()
    {
        return array(
            'facility_name'       => 'CITRUS COUNTY DETENTION FACILITY',
            'allowed_domain'      => '@corecivic.com',
            'display_mode'        => 'standalone',   // standalone | theme
            'show_header'         => 0,              // standalone mode: show the site header / menu
            'show_footer'         => 0,              // standalone mode: show the site footer
            'logbook_page_id'     => 0,
            'admin_page_id'       => 0,
            'delete_on_uninstall' => 0,
            'stay_signed_in_hours' => 0,             // 0 = Website default (2 days, ends when the browser closes)
            'help_source'         => 'none',         // Help button: none | media (a file in the Media Library) | url (a link)
            'help_media_id'       => 0,
            'help_url'            => '',
            'update_url'          => '',             // address of the update file (JSON); '' = no automatic updates
            'update_channel'      => 'stable',       // stable (live site) | test (staging copy)
            'is_staging'          => 0,
            'attach_posts'        => null,           // posts where photos/PDFs can be attached (null = every post, array = only these)              // this site is the staging (test) copy: banner on every page, no backup emails
        );
    }

    /** The Help document file must be a PDF (it opens in the browser's own PDF viewer). */
    public static function help_mimes()
    {
        return array('pdf' => 'application/pdf');
    }

    /** Is this site the staging (test) copy? */
    public static function is_staging()
    {
        return (int) self::opt('is_staging') === 1;
    }

    /** The Help PDF's attachment id (0 = none or not a PDF). */
    public static function help_media_id()
    {
        $id = (int) self::opt('help_media_id');
        return ($id && get_post_mime_type($id) === 'application/pdf' && is_readable((string) get_attached_file($id))) ? $id : 0;
    }

    /** Address the Help button opens ('' = no Help button). */
    public static function help_url()
    {
        $src = (string) self::opt('help_source');
        if ($src === 'media') {
            // Served by the logbook (see ccdf_serve_help) so the browser shows the PDF instead of downloading it.
            $id = self::help_media_id();
            if (!$id) {
                return '';
            }
            // Pretty permalinks: an address ending in the file's name (the PDF viewer shows it as the title).
            if ((string) get_option('permalink_structure') !== '' && get_option('ccdf_help_rewrite') === '1') {
                return home_url('/ccdf-help/' . rawurlencode(sanitize_file_name(basename((string) get_attached_file($id)))));
            }
            return admin_url('admin-ajax.php?action=ccdf_help');
        }
        if ($src === 'url') {
            return (string) esc_url_raw((string) self::opt('help_url'), array('http', 'https'));
        }
        return '';
    }

    public static function opt($key)
    {
        $o = wp_parse_args((array) get_option('ccdf_options', array()), self::defaults());
        return $o[$key] ?? null;
    }

    public static function update_opts($values)
    {
        $o = wp_parse_args((array) get_option('ccdf_options', array()), self::defaults());
        foreach ($values as $k => $v) {
            if (array_key_exists($k, self::defaults())) {
                $o[$k] = $v;
            }
        }
        return update_option('ccdf_options', $o, true);
    }

    /** Allowed email domain, always lower-case and starting with "@". */
    public static function domain()
    {
        $d = strtolower(trim((string) self::opt('allowed_domain')));
        if ($d === '') {
            $d = '@corecivic.com';
        }
        return $d[0] === '@' ? $d : '@' . $d;
    }

    // ---------------------------------------------------------------- settings table
    public static function get($key, $default = '')
    {
        global $wpdb;
        if (self::$cache === null) {
            self::$cache = array();
            $rows = $wpdb->get_results('SELECT setting_key, setting_value FROM `' . CCDF_DB::t('settings') . '`');
            foreach ((array) $rows as $r) {
                self::$cache[$r->setting_key] = $r->setting_value;
            }
        }
        return array_key_exists($key, self::$cache) ? self::$cache[$key] : $default;
    }

    public static function set($key, $value)
    {
        global $wpdb;
        $ok = $wpdb->replace(CCDF_DB::t('settings'), array('setting_key' => substr($key, 0, 64), 'setting_value' => substr((string) $value, 0, 255)), array('%s', '%s'));
        self::$cache = null;
        return $ok !== false;
    }

    // ---------------------------------------------------------------- theme
    /** key => array(label, primary, primary-hover, primary on dark backgrounds) */
    public static function accents()
    {
        return array(
            'navy'   => array('Navy (default)', '#1e3a8a', '#1e40af', '#7aa2f7'),
            'blue'   => array('Blue', '#1d4ed8', '#2563eb', '#60a5fa'),
            'teal'   => array('Teal', '#0f766e', '#0d9488', '#2dd4bf'),
            'green'  => array('Green', '#166534', '#15803d', '#4ade80'),
            'slate'  => array('Slate', '#334155', '#475569', '#94a3b8'),
            'purple' => array('Purple', '#5b21b6', '#6d28d9', '#a78bfa'),
            'maroon' => array('Maroon', '#881337', '#9f1239', '#fb7185'),
        );
    }

    public static function theme_default()
    {
        $v = self::get('theme_default', 'light');
        return in_array($v, array('light', 'dark', 'auto'), true) ? $v : 'light';
    }

    public static function theme_allow_user()
    {
        return self::get('theme_allow_user', '1') === '1';
    }

    public static function theme_accent()
    {
        $v = self::get('theme_accent', 'navy');
        return array_key_exists($v, self::accents()) ? $v : 'navy';
    }

    /**
     * Tabs of the Shift Log that can be put in order (Admin Panel > Appearance > Tab order): key => label.
     * Modules add theirs through the ccdf_app_tab_labels filter.
     */
    public static function tab_labels()
    {
        return (array) apply_filters('ccdf_app_tab_labels', array(
            'logging'  => '📝 Shift Log Entry',
            'history'  => '📋 Active Post History',
            'previous' => '🗂️ Previous Post History',
            'overview' => '📊 Facility Overview',
        ));
    }

    /** The tab keys in their saved order (tabs not in the saved order follow, in their usual order). */
    public static function tab_order()
    {
        $all   = array_keys(self::tab_labels());
        $saved = array_values(array_intersect(array_filter(explode(',', (string) self::get('tab_order', ''))), $all));
        return array_values(array_unique(array_merge($saved, $all)));
    }

    /** The current user's saved choice ('' when none). */
    public static function user_theme()
    {
        if (!is_user_logged_in()) {
            return '';
        }
        $v = (string) get_user_meta(get_current_user_id(), 'ccdf_theme', true);
        return in_array($v, array('light', 'dark', 'auto'), true) ? $v : '';
    }

    /** Theme in effect for the current user. */
    public static function effective_theme()
    {
        if (self::theme_allow_user() && self::user_theme() !== '') {
            return self::user_theme();
        }
        return self::theme_default();
    }

    /** Inline CSS variables for the accent colour. */
    public static function accent_css()
    {
        $a = self::accents()[self::theme_accent()];
        return '.ccdf{--ccdf-primary:' . $a[1] . ';--ccdf-primary-hover:' . $a[2] . ';--ccdf-primary-dark:' . $a[3] . ';}';
    }
}
