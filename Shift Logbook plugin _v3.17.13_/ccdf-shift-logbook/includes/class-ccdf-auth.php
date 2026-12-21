<?php
/**
 * Who is the current user in the logbook?
 *
 * Rules (same as the standalone app):
 *  - Accounts come from WordPress. Each WordPress user is mirrored into the logbook users table.
 *  - Allowed-domain accounts (e.g. @corecivic.com) can use the logbook while active.
 *  - Other-domain accounts are created "pending" and need approval in the Admin Panel; once approved
 *    (and active) they can only view the Facility Overview.
 *  - Supervisor = WordPress administrator/editor OR logbook role Supervisor/Admin.
 *  - Admin Panel = WordPress administrators (all sections) and logbook "Admin" users (limited sections).
 */

if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Auth
{
    const CAP = 'ccdf_admin_panel';

    private static $ctx = array();
    private static $lb_admin_cache = array();
    private static $syncing = false;

    public static function init()
    {
        $sync = function ($user_id) {
            self::sync_user((int) $user_id, false);
        };
        add_action('user_register', $sync, 20, 1);
        add_action('profile_update', $sync, 20, 1);
        // Deleted in WordPress: the logbook record is kept (its log entries must keep their author)
        // but it is deactivated and hidden from the Users screen.
        add_action('delete_user', array(__CLASS__, 'on_wp_user_deleted'), 10, 1);
        add_action('wpmu_delete_user', array(__CLASS__, 'on_wp_user_deleted'), 10, 1);
        add_filter('user_has_cap', array(__CLASS__, 'grant_panel_cap'), 10, 4);
        // Logbook Admin <-> WordPress role Super User (both ways).
        add_action('set_user_role', array(__CLASS__, 'on_wp_role_change'), 20, 1);
        add_action('add_user_role', array(__CLASS__, 'on_wp_role_change'), 20, 1);
        add_action('remove_user_role', array(__CLASS__, 'on_wp_role_change'), 20, 1);
        // Logbook Admins (Super Users) never see the WordPress back end.
        add_action('init', array(__CLASS__, 'block_backend'), 1);   // before wp-admin checks its own page rights
        add_filter('show_admin_bar', array(__CLASS__, 'admin_bar'), 99);
        add_filter('login_redirect', array(__CLASS__, 'login_redirect'), 99, 3);
    }

    /** The WordPress role that matches the logbook role "Admin" (it is not created by the plugin). */
    public static function super_role()
    {
        return (string) apply_filters('ccdf_super_user_role', 'super_user');
    }

    public static function super_role_exists()
    {
        return function_exists('wp_roles') && wp_roles()->is_role(self::super_role());
    }

    private static function has_super_role(WP_User $u)
    {
        return in_array(self::super_role(), (array) $u->roles, true);
    }

    /** Gives or takes the WordPress role Super User to match the logbook role (called when an Admin edits a user). */
    public static function set_super_role($wp_user, $is_admin_role)
    {
        if (!($wp_user instanceof WP_User) || !self::super_role_exists() || self::wp_is_admin($wp_user)) {
            return;
        }
        $has = self::has_super_role($wp_user);
        self::$syncing = true;
        if ($is_admin_role && !$has) {
            $wp_user->add_role(self::super_role());
        } elseif (!$is_admin_role && $has) {
            $wp_user->remove_role(self::super_role());
            if (!$wp_user->roles) {
                $wp_user->add_role(get_option('default_role', 'subscriber') ?: 'subscriber');
            }
        }
        self::$syncing = false;
        unset(self::$lb_admin_cache[$wp_user->ID]);
    }

    /** WordPress role changed (Users screen, another plugin ...): make the logbook role match. */
    public static function on_wp_role_change($user_id)
    {
        if (self::$syncing) {
            return;
        }
        $u = get_userdata((int) $user_id);
        if ($u) {
            self::match_super_role($u, true);
        }
    }

    /**
     * Super User in WordPress = Admin in the logbook. A Super User gets the logbook role Admin; a logbook Admin
     * who lost the Super User role becomes Supervisor ($from_wp), or gets the role back when it was missing.
     */
    private static function match_super_role(WP_User $u, $from_wp = false)
    {
        global $wpdb;
        if (!self::super_role_exists() || self::wp_is_admin($u)) {
            return;
        }
        $email = strtolower(trim((string) $u->user_email));
        if ($email === '') {
            return;
        }
        $U   = CCDF_DB::t('users');
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, role FROM `{$U}` WHERE email = %s", $email));
        if (!$row) {
            return;
        }
        $has = self::has_super_role($u);
        if ($has && $row->role !== 'Admin') {
            $wpdb->update($U, array('role' => 'Admin'), array('id' => (int) $row->id));
            ccdf_audit('user_role_from_wp', 'user', (int) $row->id, array('email' => $email, 'old' => $row->role, 'new' => 'Admin', 'why' => 'WordPress role ' . self::super_role()));
        } elseif (!$has && $row->role === 'Admin') {
            if ($from_wp) {
                $wpdb->update($U, array('role' => 'Supervisor'), array('id' => (int) $row->id));
                ccdf_audit('user_role_from_wp', 'user', (int) $row->id, array('email' => $email, 'old' => 'Admin', 'new' => 'Supervisor', 'why' => 'WordPress role ' . self::super_role() . ' removed'));
            } else {
                self::set_super_role($u, true);
            }
        }
        unset(self::$lb_admin_cache[$u->ID], self::$ctx[$u->ID]);
    }

    /** Logbook Admin / Super User who is not a site administrator. */
    public static function is_backend_blocked($user = null)
    {
        $user = $user ?: wp_get_current_user();
        if (!$user || !$user->ID || self::wp_is_admin($user)) {
            return false;
        }
        return self::has_super_role($user) || self::is_logbook_admin($user);
    }

    /** Where a blocked user goes instead of wp-admin: the Admin Panel page, else the logbook. */
    public static function front_url()
    {
        $pid = (int) CCDF_Settings::opt('admin_page_id');
        if ($pid && get_post_status($pid) === 'publish') {
            return get_permalink($pid);
        }
        return CCDF_Frontend::logbook_url();
    }

    public static function block_backend()
    {
        if (!is_admin() || wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON) || !is_user_logged_in()) {
            return;
        }
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (in_array($script, array('admin-ajax.php', 'admin-post.php', 'async-upload.php'), true)) {
            return;
        }
        if (self::is_backend_blocked()) {
            wp_safe_redirect(self::front_url());
            exit;
        }
    }

    public static function admin_bar($show)
    {
        return self::is_backend_blocked() ? false : $show;
    }

    public static function login_redirect($to, $requested, $user)
    {
        if ($user instanceof WP_User && self::is_backend_blocked($user)) {
            if ($to === '' || strpos($to, admin_url()) === 0 || strpos($to, '/wp-admin') !== false) {
                return self::front_url();
            }
        }
        return $to;
    }

    /** WordPress account deleted: deactivate and hide the logbook record (history stays intact). */
    public static function on_wp_user_deleted($user_id)
    {
        global $wpdb;
        $wpu = get_userdata((int) $user_id);
        if (!$wpu || trim((string) $wpu->user_email) === '') {
            return;
        }
        $U   = CCDF_DB::t('users');
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, email FROM `{$U}` WHERE email = %s", strtolower(trim($wpu->user_email))));
        if (!$row) {
            return;
        }
        $wpdb->update($U, array('is_active' => 0, 'wp_deleted' => 1), array('id' => (int) $row->id), array('%d', '%d'), array('%d'));
        ccdf_audit('user_wp_deleted', 'user', (int) $row->id, array('email' => $row->email, 'wp_user_id' => (int) $user_id));
    }

    /** Grants the Admin Panel capability to WP administrators and to active logbook Admins. */
    public static function grant_panel_cap($allcaps, $caps, $args, $user)
    {
        if (!in_array(self::CAP, (array) $caps, true) || !($user instanceof WP_User) || !$user->ID) {
            return $allcaps;
        }
        if (!empty($allcaps['manage_options'])) {
            $allcaps[self::CAP] = true;
            return $allcaps;
        }
        $allcaps[self::CAP] = self::is_logbook_admin($user);
        return $allcaps;
    }

    private static function is_logbook_admin(WP_User $user)
    {
        global $wpdb;
        if (!isset(self::$lb_admin_cache[$user->ID])) {
            $email = strtolower(trim((string) $user->user_email));
            $ok = false;
            if ($email !== '' && str_ends_with($email, CCDF_Settings::domain())) {
                $row = $wpdb->get_row($wpdb->prepare('SELECT role, is_active FROM `' . CCDF_DB::t('users') . '` WHERE email = %s', $email));
                $ok  = $row && $row->role === 'Admin' && (int) $row->is_active === 1;
            }
            self::$lb_admin_cache[$user->ID] = $ok;
        }
        return self::$lb_admin_cache[$user->ID];
    }

    /** WordPress administrator (full Admin Panel). */
    public static function wp_is_admin($user = null)
    {
        $user = $user ?: wp_get_current_user();
        return $user && $user->ID && (in_array('administrator', (array) $user->roles, true) || user_can($user, 'manage_options'));
    }

    public static function wp_is_supervisor($user)
    {
        return self::wp_is_admin($user) || in_array('editor', (array) $user->roles, true);
    }

    /**
     * Create or refresh the logbook row for a WordPress user. Returns the row or null.
     * Role is only set on creation; afterwards it is managed in the Admin Panel.
     */
    public static function sync_user($wp_user, $touch_login = false)
    {
        global $wpdb;
        if (!($wp_user instanceof WP_User)) {
            $wp_user = get_userdata((int) $wp_user);
        }
        if (!$wp_user || !$wp_user->ID) {
            return null;
        }
        $email = strtolower(trim((string) $wp_user->user_email));
        if ($email === '') {
            return null;
        }
        $U        = CCDF_DB::t('users');
        $external = !str_ends_with($email, CCDF_Settings::domain());
        list($display, $initial, $last) = ccdf_identity($wp_user);

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$U}` WHERE email = %s", $email));
        if (!$row) {
            $data = array(
                'username'      => substr($wp_user->user_login, 0, 50),
                'email'         => $email,
                'password_hash' => '$wp_managed$',
                'first_initial' => $initial,
                'last_name'     => $last,
                'display_name'  => $display,
                'role'          => $external ? 'Officer' : (self::has_super_role($wp_user) && !self::wp_is_admin($wp_user) ? 'Admin' : (self::wp_is_supervisor($wp_user) ? 'Supervisor' : 'Officer')),
                'is_active'     => 1,
                'approved'      => $external ? 0 : 1,
                'last_login_at' => $touch_login ? gmdate('Y-m-d H:i:s') : null,
            );
            $ok = $wpdb->insert($U, $data);
            if ($ok === false) {
                // Username taken (or a race with another request): make it unique and retry once.
                $data['username'] = substr($wp_user->user_login, 0, 40) . '-' . (int) $wp_user->ID;
                $wpdb->insert($U, $data);
            }
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$U}` WHERE email = %s", $email));
            if ($row) {
                ccdf_audit($external ? 'external_user_pending' : 'user_auto_import', 'user', (int) $row->id, array('email' => $email, 'role' => $data['role'], 'source' => 'wordpress'));
                // New account: give it the default logbook access of its rank (Admin Panel > Users & Roles). If the
                // rank is saved a moment later by the registration form, it is applied then (see the rank hook).
                if (!$external && function_exists('ccdf_apply_rank_default')) {
                    update_user_meta($wp_user->ID, 'ccdf_rank_default_pending', time());
                    if (ccdf_apply_rank_default($wp_user) !== '') {
                        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$U}` WHERE email = %s", $email));
                    }
                }
            } else {
                error_log('CCDF: could not create users row for ' . $email . ': ' . $wpdb->last_error);
            }
            return $row;
        }

        $upd = array();
        // The same email registered again after its WordPress account was deleted: bring the record back.
        if (isset($row->wp_deleted) && (int) $row->wp_deleted === 1) {
            $upd['wp_deleted'] = 0;
            $upd['is_active']  = 1;
            ccdf_audit('user_wp_restored', 'user', (int) $row->id, array('email' => $email, 'wp_user_id' => (int) $wp_user->ID));
        }
        if ($row->display_name !== $display) { $upd['display_name'] = $display; }
        if ($row->first_initial !== $initial) { $upd['first_initial'] = $initial; }
        if ($row->last_name !== $last) { $upd['last_name'] = $last; }
        if ($touch_login) { $upd['last_login_at'] = gmdate('Y-m-d H:i:s'); }
        if ($upd) {
            $wpdb->update($U, $upd, array('id' => (int) $row->id));
            foreach ($upd as $k => $v) {
                $row->$k = $v;
            }
        }
        if (!$external && (self::has_super_role($wp_user) xor $row->role === 'Admin')) {
            self::match_super_role($wp_user);
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$U}` WHERE email = %s", $email));
        }
        return $row;
    }

    /**
     * Context for the current request's user. $touch updates names / last login (page loads only).
     * Returns array with 'status': ok | guest | pending | denied | inactive | error, plus user data.
     */
    public static function ctx($touch = false)
    {
        $uid = get_current_user_id();
        if (isset(self::$ctx[$uid]) && !$touch) {
            return self::$ctx[$uid];
        }
        if (!$uid) {
            return self::$ctx[0] = array('status' => 'guest', 'id' => 0);
        }
        $wp_user  = wp_get_current_user();
        $email    = strtolower(trim((string) $wp_user->user_email));
        $external = $email === '' || !str_ends_with($email, CCDF_Settings::domain());   // needs approval
        $row      = self::sync_user($wp_user, $touch);
        if ($touch) {
            ccdf_sync_civilian_role($wp_user->ID);      // Civilian rank -> Subscriber (page loads only)
        }
        // Read-only (Facility Overview only): outside-domain email or Civilian rank, unless an administrator
        // switched this user to Full in Admin Panel > Users (or to Read only).
        $read_only = ccdf_is_read_only($wp_user);

        $c = array(
            'status'        => 'ok',
            'id'            => $row ? (int) $row->id : 0,
            'email'         => $email,
            'display_name'  => $row ? $row->display_name : $wp_user->display_name,
            'role'          => $row ? $row->role : 'Officer',
            'wp_user'       => $wp_user,
            'is_external'   => $read_only,
            'is_civilian'   => ccdf_is_civilian($wp_user->ID),
            'is_admin'      => self::wp_is_admin($wp_user),
            'is_lb_admin'   => false,
            'is_supervisor' => false,
        );
        if (!$row) {
            $c['status'] = 'error';
        } elseif ($external && (int) $row->approved !== 1) {
            $c['status'] = 'pending';
        } elseif ((int) $row->is_active !== 1) {
            $c['status'] = 'inactive';
        } else {
            $c['is_lb_admin']   = !$read_only && $row->role === 'Admin';
            $c['is_supervisor'] = !$read_only && (self::wp_is_supervisor($wp_user) || in_array($row->role, array('Supervisor', 'Admin'), true));
        }
        // WordPress administrators can always reach the Admin Panel, even with an outside-domain email.
        $c['can_panel'] = $c['is_admin'] || ($c['status'] === 'ok' && $c['is_lb_admin']);
        return self::$ctx[$uid] = $c;
    }

    /** Human message for a non-ok status. */
    public static function message($c)
    {
        switch ($c['status']) {
            case 'guest':
                return __('Please log in to use the shift logbook.', 'ccdf-logbook');
            case 'pending':
                return sprintf(__('Your account is waiting for approval. Accounts that do not use an official %s email address must be approved by an administrator before they can view the logbook.', 'ccdf-logbook'), CCDF_Settings::domain());
            case 'inactive':
                return __('Your logbook account is deactivated. Contact an administrator.', 'ccdf-logbook');
            case 'error':
                return __('Could not create your logbook account. Contact an administrator.', 'ccdf-logbook');
        }
        return '';
    }
}
