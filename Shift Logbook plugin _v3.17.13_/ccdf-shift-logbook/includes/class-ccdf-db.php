<?php
/**
 * Table names, installation and schema upgrades.
 *
 * The plugin works directly on the tables the standalone app used (prefix "sl_" by default),
 * so activating it on the existing site keeps every log entry, user and setting.
 * On a fresh site the tables are created and seeded with the facility defaults.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CCDF_DB
{
    const TABLES = array('users', 'shift_cards', 'post_categories', 'post', 'log_categories', 'quick_actions', 'unit_logs', 'admin_audit_log', 'settings', 'unit_logs_archive', 'log_attachments');

    /** Full table name for a logical name, e.g. t('unit_logs') => sl_unit_logs. */
    public static function t($name)
    {
        if (!in_array($name, self::TABLES, true)) {
            throw new InvalidArgumentException('Unknown CCDF table: ' . $name);
        }
        return preg_replace('/[^A-Za-z0-9_]/', '', CCDF_TABLE_PREFIX) . $name;
    }

    public static function activate($network_wide = false)
    {
        if (is_multisite() && $network_wide) {
            // The logbook is a single-site application; tables are shared by name, so install once.
            self::install();
            return;
        }
        self::install();
    }

    public static function maybe_upgrade()
    {
        if ((int) get_option('ccdf_db_version', 0) < CCDF_DB_VERSION) {
            self::install();
        }
    }

    public static function table_exists($table)
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
    }

    public static function index_exists($table, $index)
    {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = %s", $index));
    }

    public static function column_exists($table, $column)
    {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("SHOW COLUMNS FROM `{$table}` LIKE %s", $column));
    }

    /** Create missing tables, add missing columns, seed defaults on a fresh install. Safe to run repeatedly. */
    public static function install()
    {
        global $wpdb;
        $cc = $wpdb->get_charset_collate();
        $T  = array();
        foreach (self::TABLES as $n) {
            $T[$n] = self::t($n);
        }
        $created = array();

        $schemas = array(
            'users' => "CREATE TABLE `{$T['users']}` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `username` varchar(50) NOT NULL,
                `email` varchar(255) NOT NULL,
                `password_hash` varchar(255) NOT NULL DEFAULT '\$wp_managed\$',
                `first_initial` char(1) NOT NULL DEFAULT '',
                `last_name` varchar(100) NOT NULL DEFAULT '',
                `display_name` varchar(120) NOT NULL DEFAULT '',
                `role` enum('Officer','Supervisor','Admin') NOT NULL DEFAULT 'Officer',
                `is_active` tinyint(1) NOT NULL DEFAULT 1,
                `last_login_at` timestamp NULL DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                `approved` tinyint(1) NOT NULL DEFAULT 1,
                `wp_deleted` tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `username` (`username`),
                UNIQUE KEY `email` (`email`),
                KEY `idx_users_role` (`role`)
            ) ENGINE=InnoDB {$cc}",
            'shift_cards' => "CREATE TABLE `{$T['shift_cards']}` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `name` varchar(40) NOT NULL,
                `card_letter` char(1) NOT NULL DEFAULT 'X',
                `start_time` time NOT NULL,
                `end_time` time NOT NULL,
                `sort_order` tinyint(3) unsigned NOT NULL DEFAULT 0,
                `is_active` tinyint(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_shift_name` (`name`)
            ) ENGINE=InnoDB {$cc}",
            'post_categories' => "CREATE TABLE `{$T['post_categories']}` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `category_name` varchar(100) NOT NULL,
                `sort_order` int(11) DEFAULT 0,
                `is_active` tinyint(4) DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `category_name` (`category_name`)
            ) ENGINE=InnoDB {$cc}",
            'post' => "CREATE TABLE `{$T['post']}` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `category` varchar(100) NOT NULL,
                `unit_name` varchar(100) NOT NULL,
                `sort_order` int(11) DEFAULT 0,
                `is_active` tinyint(1) DEFAULT 1,
                `created_at` timestamp NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_post_unit_name` (`unit_name`)
            ) ENGINE=InnoDB {$cc}",
            'log_categories' => "CREATE TABLE `{$T['log_categories']}` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `category_name` varchar(100) NOT NULL,
                `sort_order` int(11) DEFAULT 0,
                `is_active` tinyint(1) DEFAULT 1,
                `officer_visible` tinyint(1) NOT NULL DEFAULT 1,
                `created_at` timestamp NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `category_name` (`category_name`)
            ) ENGINE=InnoDB {$cc}",
            'quick_actions' => "CREATE TABLE `{$T['quick_actions']}` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `button_label` varchar(100) NOT NULL,
                `category` varchar(100) NOT NULL,
                `details` text NOT NULL,
                `placeholder` varchar(255) NOT NULL DEFAULT '',
                `post_ids` varchar(1000) NOT NULL DEFAULT '',
                `color` varchar(7) NOT NULL DEFAULT '',
                `is_danger` tinyint(1) DEFAULT 0,
                `sort_order` int(11) DEFAULT 0,
                `is_active` tinyint(1) DEFAULT 1,
                `created_at` timestamp NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB {$cc}",
            'unit_logs' => "CREATE TABLE `{$T['unit_logs']}` (
                `id` bigint(20) NOT NULL AUTO_INCREMENT,
                `user_id` int(10) unsigned NOT NULL,
                `log_date` date NOT NULL,
                `shift` varchar(50) NOT NULL,
                `shift_id` int(10) unsigned NOT NULL,
                `unit` varchar(100) NOT NULL,
                `entry_time` varchar(10) NOT NULL,
                `category` varchar(50) NOT NULL,
                `details` text NOT NULL,
                `created_at` datetime DEFAULT current_timestamp(),
                `is_voided` tinyint(1) NOT NULL DEFAULT 0,
                `voided_by` int(10) unsigned DEFAULT NULL,
                `voided_at` datetime DEFAULT NULL,
                `void_reason` varchar(500) DEFAULT NULL,
                `client_uuid` varchar(36) DEFAULT NULL,
                `offline_sent_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_client_uuid` (`client_uuid`),
                KEY `idx_log_date_unit` (`log_date`,`unit`),
                KEY `idx_log_date_shift_unit` (`log_date`,`shift_id`,`unit`),
                KEY `idx_shift_id` (`shift_id`),
                KEY `idx_user` (`user_id`),
                KEY `idx_log_voided` (`is_voided`),
                KEY `idx_voided_by` (`voided_by`),
                CONSTRAINT `{$T['unit_logs']}_fk_shift` FOREIGN KEY (`shift_id`) REFERENCES `{$T['shift_cards']}` (`id`),
                CONSTRAINT `{$T['unit_logs']}_fk_user` FOREIGN KEY (`user_id`) REFERENCES `{$T['users']}` (`id`),
                CONSTRAINT `{$T['unit_logs']}_fk_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `{$T['users']}` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB {$cc}",
            'admin_audit_log' => "CREATE TABLE `{$T['admin_audit_log']}` (
                `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `admin_user_id` int(10) unsigned DEFAULT NULL,
                `action` varchar(50) NOT NULL,
                `target_type` varchar(50) DEFAULT NULL,
                `target_id` int(10) unsigned DEFAULT NULL,
                `details` text DEFAULT NULL,
                `ip_address` varchar(45) DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_audit_admin` (`admin_user_id`),
                KEY `idx_audit_created` (`created_at`),
                CONSTRAINT `{$T['admin_audit_log']}_fk_admin` FOREIGN KEY (`admin_user_id`) REFERENCES `{$T['users']}` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB {$cc}",
            // Photos and PDFs attached to log entries (the files live in uploads/ccdf-attachments/, not public).
            'log_attachments' => "CREATE TABLE `{$T['log_attachments']}` (
                `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                `log_id` bigint(20) NOT NULL,
                `file` varchar(255) NOT NULL,
                `name` varchar(255) NOT NULL,
                `mime` varchar(100) NOT NULL,
                `size` int(10) unsigned NOT NULL DEFAULT 0,
                `uploaded_by` int(10) unsigned DEFAULT NULL,
                `created_at` datetime NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_att_log` (`log_id`)
            ) ENGINE=InnoDB {$cc}",
            'settings' => "CREATE TABLE `{$T['settings']}` (
                `setting_key` varchar(64) NOT NULL,
                `setting_value` varchar(255) NOT NULL DEFAULT '',
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB {$cc}",
        );

        foreach ($schemas as $name => $sql) {
            if (self::table_exists($T[$name])) {
                continue;
            }
            $ok = $wpdb->query($sql);
            if ($ok === false && strpos($sql, 'FOREIGN KEY') !== false) {
                // Some hosts reject foreign keys (non-InnoDB storage). The app enforces integrity itself.
                $plain = preg_replace('/^\s*CONSTRAINT .*$\n?/m', '', $sql);
                $plain = preg_replace('/,\s*\)\s*ENGINE/', "\n) ENGINE", $plain);
                $ok = $wpdb->query($plain);
            }
            if ($ok === false) {
                error_log('CCDF install: could not create ' . $T[$name] . ': ' . $wpdb->last_error);
                continue;
            }
            $created[] = $name;
        }

        // Columns added over the life of the standalone app (older copies may lack them).
        $add_columns = array(
            array('users', 'approved', "ADD COLUMN `approved` tinyint(1) NOT NULL DEFAULT 1"),
            array('users', 'wp_deleted', "ADD COLUMN `wp_deleted` tinyint(1) NOT NULL DEFAULT 0"),
            array('quick_actions', 'color', "ADD COLUMN `color` varchar(7) NOT NULL DEFAULT '' AFTER `is_danger`"),
            array('quick_actions', 'post_ids', "ADD COLUMN `post_ids` varchar(1000) NOT NULL DEFAULT '' AFTER `placeholder`"),
            array('log_categories', 'officer_visible', "ADD COLUMN `officer_visible` tinyint(1) NOT NULL DEFAULT 1 AFTER `is_active`"),
            array('quick_actions', 'placeholder', "ADD COLUMN `placeholder` varchar(255) NOT NULL DEFAULT '' AFTER `details`"),
            array('unit_logs', 'is_voided', "ADD COLUMN `is_voided` tinyint(1) NOT NULL DEFAULT 0"),
            array('unit_logs', 'voided_by', "ADD COLUMN `voided_by` int(10) unsigned DEFAULT NULL"),
            array('unit_logs', 'voided_at', "ADD COLUMN `voided_at` datetime DEFAULT NULL"),
            array('unit_logs', 'void_reason', "ADD COLUMN `void_reason` varchar(500) DEFAULT NULL"),
            // Entries saved on the device while offline: idempotency key + when the server received them.
            array('unit_logs', 'client_uuid', "ADD COLUMN `client_uuid` varchar(36) DEFAULT NULL, ADD KEY `idx_client_uuid` (`client_uuid`)"),
            array('unit_logs', 'offline_sent_at', "ADD COLUMN `offline_sent_at` datetime DEFAULT NULL"),
        );
        foreach ($add_columns as $c) {
            $tbl = $T[$c[0]];
            if (self::table_exists($tbl) && !self::column_exists($tbl, $c[1])) {
                if ($wpdb->query("ALTER TABLE `{$tbl}` {$c[2]}") === false) {
                    error_log('CCDF upgrade: could not add ' . $tbl . '.' . $c[1] . ': ' . $wpdb->last_error);
                }
            }
        }

        // 3.6: faster searches by post, category or officer over a date range.
        if (self::table_exists($T['unit_logs'])) {
            foreach (array('idx_unit_date' => '(`unit`, `log_date`)', 'idx_category_date' => '(`category`, `log_date`)', 'idx_user_date' => '(`user_id`, `log_date`)') as $k => $cols) {
                if (!self::index_exists($T['unit_logs'], $k) && $wpdb->query("ALTER TABLE `{$T['unit_logs']}` ADD KEY `{$k}` {$cols}") === false) {
                    error_log('CCDF upgrade: could not add index ' . $k . ': ' . $wpdb->last_error);
                }
            }
            // Archive of old years: the same columns and indexes as the log (no foreign keys).
            if (!self::table_exists($T['unit_logs_archive']) && $wpdb->query("CREATE TABLE `{$T['unit_logs_archive']}` LIKE `{$T['unit_logs']}`") === false) {
                error_log('CCDF upgrade: could not create the archive table: ' . $wpdb->last_error);
            }
        }

        self::seed($created);

        // Buttons that used the old red "danger" style keep looking red under the per-button color.
        if ((int) get_option('ccdf_db_version', 0) < 6 && self::table_exists($T['quick_actions']) && self::column_exists($T['quick_actions'], 'color')) {
            $wpdb->query("UPDATE `{$T['quick_actions']}` SET color = '#dc2626' WHERE is_danger = 1 AND color = ''");
        }

        // Categories the app depends on (never renamed or removed): add any that are missing.
        $LC = $T['log_categories'];
        if (self::table_exists($LC)) {
            foreach (ccdf_required_categories() as $name) {
                if (!$wpdb->get_var($wpdb->prepare("SELECT id FROM `{$LC}` WHERE category_name = %s", $name))) {
                    $next = (int) $wpdb->get_var("SELECT MAX(sort_order) FROM `{$LC}`") + 1;
                    $wpdb->insert($LC, array('category_name' => $name, 'sort_order' => $next, 'is_active' => 1));
                }
            }
        }

        // Record the new version only when the tables this version needs exist (otherwise try again next load).
        foreach (array('unit_logs', 'unit_logs_archive', 'log_attachments') as $need) {
            if (!self::table_exists($T[$need])) {
                error_log('CCDF upgrade: ' . $T[$need] . ' is missing; the upgrade will run again.');
                return;
            }
        }
        update_option('ccdf_db_version', CCDF_DB_VERSION, false);
    }

    /** Defaults for tables that were just created (never touches existing data). */
    private static function seed($created)
    {
        global $wpdb;
        $empty = function ($name) use ($wpdb, $created) {
            return in_array($name, $created, true) && !(int) $wpdb->get_var('SELECT COUNT(*) FROM `' . self::t($name) . '`');
        };

        if ($empty('shift_cards')) {
            foreach (array(
                array('A-Card (0600-1800)', 'A', '06:00:00', '18:00:00'),
                array('B-Card (1800-0600)', 'B', '18:00:00', '06:00:00'),
                array('C-Card (0600-1800)', 'C', '06:00:00', '18:00:00'),
                array('D-Card (1800-0600)', 'D', '18:00:00', '06:00:00'),
            ) as $i => $s) {
                $wpdb->insert(self::t('shift_cards'), array('name' => $s[0], 'card_letter' => $s[1], 'start_time' => $s[2], 'end_time' => $s[3], 'sort_order' => $i + 1, 'is_active' => 1));
            }
        }
        if ($empty('post_categories')) {
            foreach (array('Housing Units', 'Shift Command & Operations', 'Specialized Posts', 'Medical') as $i => $n) {
                $wpdb->insert(self::t('post_categories'), array('category_name' => $n, 'sort_order' => $i + 1, 'is_active' => 1));
            }
        }
        if ($empty('post')) {
            $posts = array(
                array('Housing Units', 'Pod C'), array('Housing Units', 'Pod D'), array('Housing Units', 'Pod E'),
                array('Housing Units', 'Pod F'), array('Housing Units', 'H-Unit'), array('Medical', 'Medical Unit'),
                array('Shift Command & Operations', 'Shift Commander'), array('Shift Command & Operations', 'Booking'),
                array('Shift Command & Operations', 'Central Control'), array('Shift Command & Operations', 'Checkpoint'),
                array('Specialized Posts', 'Laundry'), array('Specialized Posts', 'RHU'),
            );
            foreach ($posts as $i => $p) {
                $wpdb->insert(self::t('post'), array('category' => $p[0], 'unit_name' => $p[1], 'sort_order' => $i + 1, 'is_active' => 1));
            }
        }
        if ($empty('log_categories')) {
            foreach (array('Routine', 'Count', 'Incident', 'Medical', 'Supervisor Note', CCDF_LATE_CATEGORY, 'PREA ROUNDS') as $i => $n) {
                $wpdb->insert(self::t('log_categories'), array('category_name' => $n, 'sort_order' => $i + 1, 'is_active' => 1));
            }
        }
        if ($empty('quick_actions')) {
            $qa = array(
                array('Count Complete', 'Routine', 'Count Completed.', '', 0),
                array('Security Check', 'Routine', 'Security and sanitation check completed. Area secure and all locks operational.', '', 0),
                array('Juvenile Security Check', 'Routine', 'Juvenile Security Check Completed', '', 0),
                array('Meal Distribution', 'Routine', 'Meal tray distribution initiated and supervised.', '', 0),
                array('Med Pass', 'Medical', 'Medical staff present in unit for scheduled pill call / medication distribution.', '', 0),
                array('Relieved from Post', 'Routine', '[logged in user] leaving post for shift change or reassignment. All equipment present and post briefing completed.', '', 0),
                array('Start of Shift', 'Routine', '', '', 0),
                array('LATE ENTRY', CCDF_LATE_CATEGORY, '', '', 1),
                array('PREA Rounds', 'PREA ROUNDS', 'on Post conducting unannounced PREA Compliance rounds, log book and post check.', '', 1),
                array('Mail', 'Routine', 'Mail being delivered on unit', 'Add the unit letter or number as needed', 0),
                array('Commissary', 'Routine', 'Commissary Delivered', '', 0),
            );
            foreach ($qa as $i => $q) {
                $wpdb->insert(self::t('quick_actions'), array('button_label' => $q[0], 'category' => $q[1], 'details' => $q[2], 'placeholder' => $q[3], 'is_danger' => $q[4], 'sort_order' => $i + 1, 'is_active' => 1));
            }
        }
        if ($empty('settings')) {
            foreach (array('theme_default' => 'light', 'theme_allow_user' => '1', 'theme_accent' => 'navy') as $k => $v) {
                $wpdb->insert(self::t('settings'), array('setting_key' => $k, 'setting_value' => $v));
            }
        }
    }
}
