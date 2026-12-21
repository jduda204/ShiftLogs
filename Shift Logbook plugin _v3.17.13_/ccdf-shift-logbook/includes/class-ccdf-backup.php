<?php
/**
 * Automatic backups of the logbook tables.
 *
 * A daily WP-Cron job writes a gzip-compressed SQL dump of every logbook table (sl_*) to
 * wp-content/uploads/ccdf-backups/ (web access blocked), keeps the newest N files and can email
 * a copy to an off-site address. Administrators can also run, download and delete backups from
 * Admin Panel > Backups. Restoring = importing the .sql.gz file with phpMyAdmin or mysql.
 */

if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Backup
{
    const HOOK       = 'ccdf_daily_backup';
    const OPT        = 'ccdf_backup';
    const STATUS_OPT = 'ccdf_backup_status';
    const LOCK       = 'ccdf_backup_lock';
    const FILE_RE    = '/^ccdf-backup-\d{8}-\d{6}-[a-z0-9]{12}\.sql\.gz$/';
    const EMAIL_MAX  = 10485760;   // attach to email only up to 10 MB

    public static function init()
    {
        add_action(self::HOOK, array(__CLASS__, 'run_scheduled'));
        add_action('init', array(__CLASS__, 'ensure_schedule'), 20);
    }

    public static function defaults()
    {
        return array('enabled' => 1, 'hour' => 2, 'keep' => 14, 'email' => '');
    }

    public static function opts()
    {
        return wp_parse_args((array) get_option(self::OPT, array()), self::defaults());
    }

    public static function save_opts($new)
    {
        update_option(self::OPT, array_merge(self::opts(), $new), false);
        wp_clear_scheduled_hook(self::HOOK);
        self::ensure_schedule();
    }

    public static function status()
    {
        return (array) get_option(self::STATUS_OPT, array());
    }

    /** Keep exactly one daily event, at the chosen hour (facility time zone), while enabled. */
    public static function ensure_schedule()
    {
        $o    = self::opts();
        $next = wp_next_scheduled(self::HOOK);
        if (!(int) $o['enabled']) {
            if ($next) {
                wp_clear_scheduled_hook(self::HOOK);
            }
            return;
        }
        if ($next) {
            return;
        }
        $tz  = wp_timezone();
        $run = new DateTime('today', $tz);
        $run->setTime((int) $o['hour'], 7);           // a few minutes past the hour
        if ($run->getTimestamp() <= time()) {
            $run->modify('+1 day');
        }
        wp_schedule_event($run->getTimestamp(), 'daily', self::HOOK);
    }

    public static function unschedule()
    {
        wp_clear_scheduled_hook(self::HOOK);
    }

    // ------------------------------------------------------------------ storage
    public static function dir()
    {
        $up  = wp_upload_dir(null, false);
        $dir = trailingslashit($up['basedir']) . 'ccdf-backups';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        // Block web access on Apache, LiteSpeed and IIS; nginx ignores these, but the file names are random.
        $guards = array(
            '.htaccess'  => "# CCDF Shift Logbook backups: no web access\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'index.php'  => "<?php // Silence is golden.\n",
            'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
        );
        foreach ($guards as $f => $body) {
            if (!file_exists($dir . '/' . $f)) {
                @file_put_contents($dir . '/' . $f, $body);
            }
        }
        return $dir;
    }

    /** Newest first: array of [name, size, time]. */
    public static function files()
    {
        $dir = self::dir();
        $out = array();
        foreach ((array) glob($dir . '/ccdf-backup-*.sql.gz') as $path) {
            $name = basename($path);
            if (preg_match(self::FILE_RE, $name)) {
                $out[] = array('name' => $name, 'size' => (int) filesize($path), 'time' => (int) filemtime($path));
            }
        }
        usort($out, function ($a, $b) {
            return strcmp($b['name'], $a['name']);
        });
        return $out;
    }

    public static function path_for($name)
    {
        $name = basename((string) $name);
        if (!preg_match(self::FILE_RE, $name)) {
            return null;
        }
        $path = self::dir() . '/' . $name;
        return is_file($path) ? $path : null;
    }

    public static function delete($name)
    {
        $path = self::path_for($name);
        return $path ? @unlink($path) : false;
    }

    private static function prune($keep)
    {
        $keep = max(1, (int) $keep);
        foreach (array_slice(self::files(), $keep) as $f) {
            @unlink(self::dir() . '/' . $f['name']);
        }
    }

    // ------------------------------------------------------------------ run
    public static function run_scheduled()
    {
        if (!(int) self::opts()['enabled']) {
            return;
        }
        self::create('scheduled');
    }

    /**
     * Writes a backup. Returns array('ok' => bool, 'file' => name, 'size' => bytes, 'rows' => n, 'error' => msg).
     */
    public static function create($trigger = 'manual')
    {
        if (get_transient(self::LOCK)) {
            return array('ok' => false, 'error' => 'A backup is already running. Try again in a few minutes.');
        }
        set_transient(self::LOCK, 1, 15 * MINUTE_IN_SECONDS);
        if (function_exists('set_time_limit')) {
            @set_time_limit(600);
        }
        $result = self::dump();
        delete_transient(self::LOCK);

        $o = self::opts();
        $result['trigger'] = $trigger;
        $result['time']    = time();
        if ($result['ok']) {
            self::prune($o['keep']);
            $result['emailed'] = self::email_copy($result);
        } elseif ($o['email'] !== '' && !CCDF_Settings::is_staging()) {
            wp_mail($o['email'], '[' . CCDF_Settings::opt('facility_name') . '] Logbook backup FAILED', "The automatic logbook backup failed:\n\n" . $result['error'] . "\n\nSite: " . home_url('/'));
        }
        update_option(self::STATUS_OPT, $result, false);
        ccdf_audit($result['ok'] ? 'backup_created' : 'backup_failed', 'backup', null, array(
            'trigger' => $trigger, 'file' => $result['file'] ?? '', 'size' => $result['size'] ?? 0,
            'rows' => $result['rows'] ?? 0, 'emailed' => $result['emailed'] ?? '', 'error' => $result['error'] ?? '',
        ));
        return $result;
    }

    private static function dump()
    {
        global $wpdb;
        if (!function_exists('gzopen')) {
            return array('ok' => false, 'error' => 'The PHP zlib extension is not available on this server.');
        }
        $name = 'ccdf-backup-' . wp_date('Ymd-His') . '-' . strtolower(wp_generate_password(12, false, false)) . '.sql.gz';
        $path = self::dir() . '/' . $name;
        $tmp  = $path . '.part';
        $gz   = @gzopen($tmp, 'wb6');
        if (!$gz) {
            return array('ok' => false, 'error' => 'Cannot write to the backup folder (' . self::dir() . '). Check its permissions.');
        }
        $w = function ($s) use ($gz) {
            gzwrite($gz, $s);
        };
        $w("-- CCDF Shift Logbook backup\n");
        $w('-- Site: ' . home_url('/') . "\n");
        $w('-- Created: ' . wp_date('Y-m-d H:i:s T') . "\n");
        $w('-- Plugin version: ' . CCDF_VERSION . ', schema ' . (int) get_option('ccdf_db_version') . ', table prefix ' . CCDF_TABLE_PREFIX . "\n");
        $w("-- Restore: import this file into the website's database (phpMyAdmin > Import, or: gunzip < file | mysql dbname).\n");
        $w("-- It replaces the logbook tables only; other website tables are not touched.\n\n");
        $w("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

        $rows_total = 0;
        $tables     = array();
        foreach (CCDF_DB::TABLES as $logical) {
            $t = CCDF_DB::t($logical);
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) === $t) {
                $tables[] = $t;
            }
        }
        if (!$tables) {
            gzclose($gz);
            @unlink($tmp);
            return array('ok' => false, 'error' => 'No logbook tables were found.');
        }
        foreach ($tables as $t) {
            $create = $wpdb->get_row("SHOW CREATE TABLE `{$t}`", ARRAY_N);
            if (!$create || empty($create[1])) {
                gzclose($gz);
                @unlink($tmp);
                return array('ok' => false, 'error' => "Could not read the structure of {$t}: " . $wpdb->last_error);
            }
            $w("-- ----------------------------------------------------------\n-- Table `{$t}`\n");
            $w("DROP TABLE IF EXISTS `{$t}`;\n" . $create[1] . ";\n\n");

            $cols = $wpdb->get_col("SHOW COLUMNS FROM `{$t}`");
            $pk   = $wpdb->get_results("SHOW KEYS FROM `{$t}` WHERE Key_name = 'PRIMARY'");
            $order = $pk ? ' ORDER BY ' . implode(', ', array_map(function ($k) { return '`' . $k->Column_name . '`'; }, $pk)) : '';
            $col_list = '`' . implode('`, `', $cols) . '`';
            $batch = 500;
            for ($offset = 0; ; $offset += $batch) {
                $rows = $wpdb->get_results("SELECT * FROM `{$t}`{$order} LIMIT {$batch} OFFSET {$offset}", ARRAY_N);
                if ($wpdb->last_error) {
                    gzclose($gz);
                    @unlink($tmp);
                    return array('ok' => false, 'error' => "Could not read {$t}: " . $wpdb->last_error);
                }
                if (!$rows) {
                    break;
                }
                $values = array();
                foreach ($rows as $r) {
                    $vals = array();
                    foreach ($r as $v) {
                        $vals[] = $v === null ? 'NULL' : "'" . $wpdb->_real_escape($v) . "'";
                    }
                    $values[] = '(' . implode(',', $vals) . ')';
                }
                $w("INSERT INTO `{$t}` ({$col_list}) VALUES\n" . implode(",\n", $values) . ";\n");
                $rows_total += count($rows);
                if (count($rows) < $batch) {
                    break;
                }
            }
            $w("\n");
        }
        $w("SET FOREIGN_KEY_CHECKS = 1;\n-- End of backup\n");
        gzclose($gz);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return array('ok' => false, 'error' => 'Could not finish writing the backup file.');
        }
        return array('ok' => true, 'file' => $name, 'size' => (int) filesize($path), 'rows' => $rows_total, 'tables' => count($tables));
    }

    /** Emails the backup (or a notice if it is too large). Returns 'attached', 'notice', 'failed' or ''. */
    private static function email_copy($result)
    {
        $to = self::opts()['email'];
        if ($to === '' || !is_email($to) || CCDF_Settings::is_staging()) {
            return '';      // the staging copy never emails backups
        }
        $facility = (string) CCDF_Settings::opt('facility_name');
        $path     = self::dir() . '/' . $result['file'];
        $body     = "Logbook backup for {$facility}\n\nFile: {$result['file']}\nSize: " . size_format($result['size']) .
                    "\nRows: {$result['rows']}\nCreated: " . wp_date('m/d/Y H:i') . "\nSite: " . home_url('/') . "\n\n";
        if ($result['size'] <= self::EMAIL_MAX) {
            $body .= "The backup is attached. Keep it somewhere safe; it contains the full logbook, including RHU records.\n";
            $ok = wp_mail($to, "[{$facility}] Logbook backup " . wp_date('m/d/Y'), $body, '', array($path));
            return $ok ? 'attached' : 'failed';
        }
        $body .= 'The backup is larger than ' . size_format(self::EMAIL_MAX) . " and was not attached. Download it from Admin Panel > Backups.\n";
        return wp_mail($to, "[{$facility}] Logbook backup " . wp_date('m/d/Y') . ' (not attached)', $body) ? 'notice' : 'failed';
    }

    /** Streams a backup file to the browser. */
    public static function send($name)
    {
        $path = self::path_for($name);
        if (!$path) {
            wp_die(esc_html__('Backup file not found.', 'ccdf-logbook'), '', array('response' => 404, 'back_link' => true));
        }
        ccdf_audit('backup_downloaded', 'backup', null, array('file' => basename($path)));
        nocache_headers();
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        while (ob_get_level()) {
            ob_end_clean();
        }
        readfile($path);
        exit;
    }
}
