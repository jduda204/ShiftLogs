<?php
/**
 * Photos and PDFs attached to log entries.
 *  - Files are kept in wp-content/uploads/ccdf-attachments/YYYY/MM/ under random names; web access to that
 *    folder is blocked (.htaccess / web.config / index.php), so they are only reachable through the logbook.
 *  - POST ccdf/v1/logs/<id>/attachments (multipart, field "file"): the officer who wrote the entry, within an
 *    hour of saving it, or a supervisor at any time. Up to 5 files per entry; JPG, PNG, GIF, WebP or PDF.
 *  - admin-ajax.php?action=ccdf_att&id=N: the file, shown in the browser (signed-in logbook users only).
 */
if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Attachments
{
    const MAX_FILES = 5;
    const MAX_BYTES = 10485760;       // 10 MB (lower if the server's upload limit is lower)
    const EDIT_WINDOW = 3600;         // the author may attach for an hour after saving

    public static function init()
    {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('wp_ajax_ccdf_att', array(__CLASS__, 'serve'));
        add_action('wp_ajax_nopriv_ccdf_att', array(__CLASS__, 'serve'));
    }

    /** Posts where files can be attached: null = every post, or a list of post names (Admin Panel > Settings). */
    public static function allowed_posts()
    {
        $p = CCDF_Settings::opt('attach_posts');
        return is_array($p) ? array_values(array_map('strval', $p)) : null;
    }

    /** Can files be attached to entries of this post? */
    public static function allowed_on($unit)
    {
        $p = self::allowed_posts();
        return $p === null || in_array((string) $unit, $p, true);
    }

    /** File types allowed (extension => mime). */
    public static function mimes()
    {
        return array('jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'pdf' => 'application/pdf');
    }

    /** Largest file accepted, in bytes (10 MB or the server's limit, whichever is lower). */
    public static function max_bytes()
    {
        return (int) min(self::MAX_BYTES, wp_max_upload_size());
    }

    /** The protected folder (created with its blocking files on first use). Returns the path or ''. */
    public static function dir()
    {
        $up = wp_upload_dir(null, false);
        if (!empty($up['error']) && empty($up['basedir'])) {
            return '';
        }
        $dir = trailingslashit($up['basedir']) . 'ccdf-attachments';
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return '';
        }
        if (!file_exists($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "# CCDF Shift Logbook attachments: served only through the logbook.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
            @file_put_contents($dir . '/web.config', "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
        return $dir;
    }

    public static function routes()
    {
        register_rest_route('ccdf/v1', '/logs/(?P<id>\d+)/attachments', array(
            'methods'             => 'POST',
            'callback'            => array(__CLASS__, 'rest_upload'),
            'permission_callback' => array('CCDF_REST', 'perm_officer'),
        ));
    }

    private static function fail($msg, $status = 422)
    {
        return new WP_REST_Response(array('success' => false, 'error' => $msg), $status);
    }

    public static function rest_upload(WP_REST_Request $req)
    {
        global $wpdb;
        $c   = CCDF_Auth::ctx();
        $id  = (int) $req['id'];
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, user_id, unit, log_date, entry_time, created_at, is_voided FROM `' . CCDF_DB::t('unit_logs') . '` WHERE id = %d', $id));
        if (!$row) {
            return self::fail('That log entry was not found.', 404);
        }
        $is_sup = !empty($c['is_supervisor']);
        $mine   = (int) $row->user_id === (int) $c['id'];
        $age    = time() - (int) strtotime(get_gmt_from_date((string) $row->created_at));
        if (!$is_sup && !($mine && $age <= self::EDIT_WINDOW)) {
            return self::fail('Files can be attached by the officer who wrote the entry, within an hour of saving it, or by a supervisor.', 403);
        }
        if ((int) $row->is_voided === 1) {
            return self::fail('This entry is voided; files cannot be attached to it.', 409);
        }
        if (!self::allowed_on($row->unit)) {
            return self::fail('Attachments are turned off for ' . $row->unit . ' (Admin Panel > Settings > Attachments).', 403);
        }
        $T = CCDF_DB::t('log_attachments');
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$T}` WHERE log_id = %d", $id)) >= self::MAX_FILES) {
            return self::fail('This entry already has ' . self::MAX_FILES . ' files attached (the most allowed).', 409);
        }
        $f = $_FILES['file'] ?? null;
        if (!$f || !is_array($f) || !isset($f['tmp_name']) || is_array($f['tmp_name'])) {
            return self::fail('No file was received.');
        }
        if ((int) $f['error'] !== UPLOAD_ERR_OK) {
            return self::fail((int) $f['error'] === UPLOAD_ERR_INI_SIZE || (int) $f['error'] === UPLOAD_ERR_FORM_SIZE
                ? 'The file is larger than the server allows (' . size_format(self::max_bytes()) . ').' : 'The file did not upload completely. Try again.');
        }
        if ((int) $f['size'] <= 0 || (int) $f['size'] > self::max_bytes()) {
            return self::fail('Files can be up to ' . size_format(self::max_bytes()) . '.');
        }
        $name  = sanitize_file_name(wp_unslash((string) $f['name']));
        $check = wp_check_filetype_and_ext($f['tmp_name'], $name, self::mimes());
        if (empty($check['ext']) || empty($check['type'])) {
            return self::fail('Only photos (JPG, PNG, GIF, WebP) and PDF files can be attached.');
        }
        if (strpos($check['type'], 'image/') === 0 && !@getimagesize($f['tmp_name'])) {
            return self::fail('That file is not a readable picture.');
        }
        if ($check['type'] === 'application/pdf') {
            $head = (string) @file_get_contents($f['tmp_name'], false, null, 0, 5);
            if (strpos($head, '%PDF') !== 0) {
                return self::fail('That file is not a readable PDF.');
            }
        }
        $base = self::dir();
        if ($base === '') {
            return self::fail('The attachments folder could not be created on the server.', 500);
        }
        $sub = wp_date('Y/m');
        if (!wp_mkdir_p($base . '/' . $sub)) {
            return self::fail('The attachments folder could not be created on the server.', 500);
        }
        $rel = $sub . '/' . $id . '-' . strtolower(wp_generate_password(16, false, false)) . '.' . $check['ext'];
        if (!@move_uploaded_file($f['tmp_name'], $base . '/' . $rel)) {
            return self::fail('The file could not be saved on the server.', 500);
        }
        @chmod($base . '/' . $rel, 0640);
        $label = mb_substr($name !== '' ? $name : ('attachment.' . $check['ext']), 0, 200);
        $ok = $wpdb->insert($T, array('log_id' => $id, 'file' => $rel, 'name' => $label, 'mime' => $check['type'], 'size' => (int) $f['size'],
            'uploaded_by' => (int) $c['id'], 'created_at' => current_time('mysql')), array('%d', '%s', '%s', '%s', '%d', '%d', '%s'));
        if ($ok === false) {
            @unlink($base . '/' . $rel);
            return self::fail('Could not record the attachment.', 500);
        }
        $aid = (int) $wpdb->insert_id;
        ccdf_audit('attachment_added', 'log_entry', $id, array('file' => $label, 'type' => $check['type'], 'size' => (int) $f['size'], 'post' => $row->unit, 'later' => !$mine || $age > 120));
        return new WP_REST_Response(array('success' => true, 'file' => self::shape((object) array('id' => $aid, 'name' => $label, 'mime' => $check['type'], 'size' => (int) $f['size']))), 200);
    }

    /** What the pages need about one attachment. */
    public static function shape($a)
    {
        return array(
            'id'    => (int) $a->id,
            'name'  => (string) $a->name,
            'mime'  => (string) $a->mime,
            'size'  => size_format((int) $a->size),
            'image' => strpos((string) $a->mime, 'image/') === 0,
            'url'   => admin_url('admin-ajax.php?action=ccdf_att&id=' . (int) $a->id),
        );
    }

    /** Attachments of these log entries: array(log_id => array(shape, ...)). */
    public static function for_logs($log_ids)
    {
        global $wpdb;
        $ids = array_values(array_filter(array_map('intval', (array) $log_ids)));
        if (!$ids || !CCDF_DB::table_exists(CCDF_DB::t('log_attachments'))) {
            return array();
        }
        $out = array();
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $wpdb->get_results('SELECT id, log_id, name, mime, size FROM `' . CCDF_DB::t('log_attachments') . '` WHERE log_id IN (' . implode(',', $chunk) . ') ORDER BY id');
            foreach ((array) $rows as $r) {
                $out[(int) $r->log_id][] = self::shape($r);
            }
        }
        return $out;
    }

    /** Sends one attachment to the browser (shown, not downloaded). Signed-in logbook users only. */
    public static function serve()
    {
        global $wpdb;
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if (!is_user_logged_in()) {
            wp_safe_redirect(wp_login_url(admin_url('admin-ajax.php?action=ccdf_att&id=' . $id)));
            exit;
        }
        $c = CCDF_Auth::ctx();
        if ($c['status'] !== 'ok') {
            wp_die(esc_html__('You do not have access to logbook attachments.', 'ccdf-logbook'), '', array('response' => 403));
        }
        $a    = $id ? $wpdb->get_row($wpdb->prepare('SELECT * FROM `' . CCDF_DB::t('log_attachments') . '` WHERE id = %d', $id)) : null;
        $base = self::dir();
        $path = ($a && $base !== '') ? $base . '/' . ltrim(str_replace(array('..', '\\'), '', (string) $a->file), '/') : '';
        if (!$a || $path === '' || !is_readable($path)) {
            wp_die(esc_html__('That attachment was not found.', 'ccdf-logbook'), '', array('response' => 404));
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: ' . $a->mime);
        header('Content-Disposition: inline; filename="' . str_replace('"', '', sanitize_file_name($a->name)) . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        if (strpos((string) $a->mime, 'image/') === 0) {
            header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");   // a picture can never run code
        }
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }
}
