<?php
/**
 * Admin Panel > Settings > Plugin update.
 *
 * Site administrators and logbook Admins (WordPress role Super User) can update the plugin from the Admin Panel,
 * without the WordPress back end:
 *   1. Upload a plugin zip. It is checked (it must be this plugin) and its version and details are shown next to
 *      the installed version. Nothing is installed yet.
 *   2. Tick "I have reviewed this update" and click Install. The upload is installed over this version.
 * Or install the version offered by the update channel (Settings > Updates), checked against its sha256.
 * Every step is written to the Audit Log.
 */
if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Plugin_Update
{
    const MAIN = 'ccdf-shift-logbook/ccdf-shift-logbook.php';

    /** Site administrators and logbook Admins (Super Users). */
    public static function can()
    {
        $c = CCDF_Auth::ctx();
        return !empty($c['is_admin']) || (!empty($c['is_lb_admin']) && ($c['status'] ?? '') === 'ok');
    }

    /** False when the site forbids installing files (DISALLOW_FILE_MODS). */
    public static function file_mods_ok()
    {
        return !function_exists('wp_is_file_mod_allowed') || wp_is_file_mod_allowed('ccdf_plugin_update');
    }

    private static function key($what)
    {
        return 'ccdf_upd_' . $what . '_' . get_current_user_id();
    }

    /** The upload waiting for confirmation (array) or null. */
    public static function pending()
    {
        $p = get_transient(self::key('pending'));
        if (!is_array($p) || empty($p['path']) || !is_file($p['path'])) {
            return null;
        }
        return $p;
    }

    private static function drop_pending()
    {
        $p = get_transient(self::key('pending'));
        if (is_array($p) && !empty($p['path']) && is_file($p['path'])) {
            @unlink($p['path']);
        }
        delete_transient(self::key('pending'));
    }

    private static function dir()
    {
        $d = trailingslashit(get_temp_dir()) . 'ccdf-updates';
        if (!is_dir($d)) {
            wp_mkdir_p($d);
        }
        if (is_dir($d) && !file_exists($d . '/index.php')) {
            @file_put_contents($d . '/index.php', '<?php // Silence');
            @file_put_contents($d . '/.htaccess', 'Deny from all');
        }
        return $d;
    }

    /**
     * Reads a plugin zip: array(version, name, description, requires, requires_php, changelog, size, sha256,
     * files, built) or WP_Error when it is not this plugin.
     */
    public static function inspect($path)
    {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('ccdf_upd', 'This server cannot open zip files (the PHP zip extension is missing).');
        }
        $z = new ZipArchive();
        if ($z->open($path) !== true) {
            return new WP_Error('ccdf_upd', 'The file is not a valid zip file.');
        }
        $main = $z->getFromName(self::MAIN);
        if ($main === false) {
            $z->close();
            return new WP_Error('ccdf_upd', 'This zip is not the CCDF Shift Logbook plugin (it has no ccdf-shift-logbook/ccdf-shift-logbook.php). Use the "Shift Logbook plugin (vX.Y.Z).zip" file.');
        }
        $hdr = array();
        foreach (array('name' => 'Plugin Name', 'version' => 'Version', 'description' => 'Description', 'author' => 'Author', 'requires' => 'Requires at least', 'requires_php' => 'Requires PHP') as $k => $label) {
            $hdr[$k] = preg_match('/^[ \t\/*#@]*' . preg_quote($label, '/') . ':(.*)$/mi', substr($main, 0, 8192), $m) ? trim(_cleanup_header_comment($m[1])) : '';
        }
        if ($hdr['name'] !== 'CCDF Shift Logbook' || !preg_match('/^\d+(\.\d+){1,3}$/', $hdr['version'])) {
            $z->close();
            return new WP_Error('ccdf_upd', 'This zip is not a CCDF Shift Logbook release (plugin name "' . $hdr['name'] . '", version "' . $hdr['version'] . '").');
        }
        $changelog = '';
        $readme = $z->getFromName('ccdf-shift-logbook/readme.txt');
        if (is_string($readme) && preg_match('/^= *' . preg_quote($hdr['version'], '/') . ' *=\s*\n(.*?)(?=^= *\d|^==|\z)/ms', $readme, $m)) {
            $changelog = trim($m[1]);
        }
        $newest = 0;
        $files  = 0;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $st = $z->statIndex($i);
            if (!$st) {
                continue;
            }
            if (strpos($st['name'], 'ccdf-shift-logbook/') !== 0 || strpos($st['name'], '..') !== false) {
                $z->close();
                return new WP_Error('ccdf_upd', 'The zip has files outside the ccdf-shift-logbook folder, so it was refused.');
            }
            if (substr($st['name'], -1) !== '/') {
                $files++;
                $newest = max($newest, (int) $st['mtime']);
            }
        }
        $z->close();
        return $hdr + array(
            'changelog' => $changelog,
            'size'      => (int) filesize($path),
            'sha256'    => (string) hash_file('sha256', $path),
            'files'     => $files,
            'built'     => $newest,
        );
    }

    /** Settings POST actions. Returns array(type 'm'|'e', message). */
    public static function handle($action)
    {
        if (!self::can()) {
            return array('e', 'Only site administrators and logbook Admins (Super Users) can update the plugin.');
        }
        if (!self::file_mods_ok()) {
            return array('e', 'This site does not allow installing files (DISALLOW_FILE_MODS), so the plugin cannot be updated here.');
        }
        switch ($action) {
            case 'upd_upload':
                return self::upload();
            case 'upd_cancel':
                $p = self::pending();
                self::drop_pending();
                if ($p) {
                    ccdf_audit('plugin_update_cancelled', 'settings', null, array('version' => $p['version'], 'file' => $p['filename']));
                }
                return array('m', 'The uploaded file was removed. Nothing was installed.');
            case 'upd_install':
                $p = self::pending();
                if (!$p) {
                    return array('e', 'There is no uploaded update waiting. Upload the zip again.');
                }
                if (empty($_POST['upd_ack'])) {
                    return array('e', 'Tick "I have reviewed this update" to confirm, then click Install.');
                }
                if (!hash_equals($p['sha256'], (string) hash_file('sha256', $p['path']))) {
                    self::drop_pending();
                    return array('e', 'The uploaded file changed after it was checked, so it was not installed. Upload it again.');
                }
                $r = self::install($p['path'], $p['version'], 'upload', $p['filename']);
                self::drop_pending();
                return $r;
            case 'upd_channel':
                if (empty($_POST['upd_ack'])) {
                    return array('e', 'Tick "I have reviewed this update" to confirm, then click Install.');
                }
                return self::from_channel();
        }
        return array('e', 'Unknown action.');
    }

    private static function upload()
    {
        $f = $_FILES['upd_zip'] ?? null;
        if (!$f || !is_array($f) || (int) ($f['error'] ?? 4) === UPLOAD_ERR_NO_FILE) {
            return array('e', 'Choose the plugin zip file to upload.');
        }
        if ((int) $f['error'] !== UPLOAD_ERR_OK) {
            $why = in_array((int) $f['error'], array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)
                ? 'it is larger than this server accepts (' . size_format(wp_max_upload_size()) . ')' : 'upload error ' . (int) $f['error'];
            return array('e', 'The file was not received: ' . $why . '.');
        }
        $name = sanitize_text_field(wp_unslash((string) $f['name']));
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
            return array('e', 'Upload the plugin .zip file ("Shift Logbook plugin (vX.Y.Z).zip").');
        }
        if (!is_uploaded_file($f['tmp_name']) && !apply_filters('ccdf_update_allow_local_file', false)) {
            return array('e', 'The upload could not be read.');
        }
        self::drop_pending();
        $dest = trailingslashit(self::dir()) . 'upload-' . get_current_user_id() . '-' . wp_generate_password(12, false) . '.zip';
        if (!@move_uploaded_file($f['tmp_name'], $dest) && !@copy($f['tmp_name'], $dest)) {
            return array('e', 'The upload could not be saved on the server.');
        }
        $info = self::inspect($dest);
        if (is_wp_error($info)) {
            @unlink($dest);
            ccdf_audit('plugin_update_rejected', 'settings', null, array('file' => $name, 'reason' => $info->get_error_message()));
            return array('e', $info->get_error_message());
        }
        $info['path']     = $dest;
        $info['filename'] = $name;
        $info['uploaded'] = time();
        set_transient(self::key('pending'), $info, HOUR_IN_SECONDS);
        ccdf_audit('plugin_update_uploaded', 'settings', null, array('file' => $name, 'version' => $info['version'], 'installed' => CCDF_VERSION, 'sha256' => $info['sha256']));
        return array('m', 'Uploaded version ' . $info['version'] . '. Review it below, then confirm to install.');
    }

    private static function from_channel()
    {
        $e = CCDF_Updater::remote(true);
        if (is_wp_error($e)) {
            return array('e', $e->get_error_message());
        }
        $want = strtolower(trim((string) ($e['sha256'] ?? '')));
        if (!preg_match('/^[a-f0-9]{64}$/', $want)) {
            return array('e', 'The update file has no valid "sha256" checksum, so the update was not installed.');
        }
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $tmp = download_url((string) $e['download_url'], 300);
        if (is_wp_error($tmp)) {
            return array('e', 'The download failed: ' . $tmp->get_error_message() . ' (' . rawurldecode((string) $e['download_url']) . '). The zip must be in the same folder as the update file set in Settings > Updates and staging.');
        }
        if (!hash_equals($want, (string) hash_file('sha256', $tmp))) {
            @unlink($tmp);
            ccdf_audit('plugin_update_rejected', 'settings', null, array('source' => 'channel', 'version' => $e['version'], 'reason' => 'checksum mismatch'));
            return array('e', 'The downloaded update does not match its checksum, so it was not installed. Nothing was changed.');
        }
        $info = self::inspect($tmp);
        if (is_wp_error($info)) {
            @unlink($tmp);
            return array('e', $info->get_error_message());
        }
        $r = self::install($tmp, $info['version'], 'channel ' . CCDF_Updater::channel(), rawurldecode(basename((string) parse_url((string) $e['download_url'], PHP_URL_PATH))));
        @unlink($tmp);
        return $r;
    }

    /** Installs the zip over this plugin (keeps it active). */
    private static function install($zip, $version, $source, $file)
    {
        foreach (array('file.php', 'misc.php', 'plugin.php', 'class-wp-upgrader.php') as $inc) {
            require_once ABSPATH . 'wp-admin/includes/' . $inc;
        }
        // Logbook Admins (Super Users) have no WordPress plugin rights; give them only for this install.
        $grant = function ($allcaps) {
            $allcaps['install_plugins'] = $allcaps['update_plugins'] = true;
            return $allcaps;
        };
        add_filter('user_has_cap', $grant, 99);
        $from     = CCDF_VERSION;
        $skin     = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $res      = $upgrader->install($zip, array('overwrite_package' => true, 'clear_update_cache' => true));
        remove_filter('user_has_cap', $grant, 99);
        if (is_wp_error($res) || !$res) {
            $msg = is_wp_error($res) ? $res->get_error_message() : (is_wp_error($skin->result) ? $skin->result->get_error_message() : implode(' ', (array) $skin->get_error_messages()));
            ccdf_audit('plugin_update_failed', 'settings', null, array('from' => $from, 'to' => $version, 'source' => $source, 'file' => $file, 'reason' => $msg));
            return array('e', 'The update was not installed: ' . ($msg !== '' ? $msg : 'unknown error') . ' Version ' . $from . ' is still in use.');
        }
        if (!is_plugin_active(CCDF_Updater::basename())) {
            activate_plugin(CCDF_Updater::basename(), '', false, true);
        }
        delete_site_transient('update_plugins');
        delete_site_transient(CCDF_Updater::CACHE);
        ccdf_audit('plugin_updated', 'settings', null, array('from' => $from, 'to' => $version, 'source' => $source, 'file' => $file));
        set_transient(self::key('done'), array('from' => $from, 'to' => $version, 'source' => $source, 'time' => time()), 10 * MINUTE_IN_SECONDS);
        return array('m', 'Update installed: version ' . $from . ' was replaced by version ' . $version . '.');
    }

    /** The acknowledgement shown once after an install. */
    public static function take_done()
    {
        $d = get_transient(self::key('done'));
        delete_transient(self::key('done'));
        return is_array($d) ? $d : null;
    }

    private static function cmp_label($v)
    {
        $c = version_compare($v, CCDF_VERSION);
        return $c > 0 ? array('newer', '⬆️ Newer than the installed version')
            : ($c === 0 ? array('same', '↔️ The same version as installed (reinstall)') : array('older', '⚠️ OLDER than the installed version (this is a downgrade)'));
    }

    /** The Plugin update card (Settings). */
    public static function render($form_action)
    {
        $done    = self::take_done();
        $p       = self::pending();
        $mods_ok = self::file_mods_ok();
        ob_start();
        ?>
  <div class="card" id="plugin-update">
    <h3>⬆️ Plugin update</h3>
    <?php if ($done): ?>
      <div class="alert-success upd-ack" role="status" style="margin-bottom:12px;">✅ <strong>Update complete.</strong> Version <?php echo esc_html($done['from']); ?> was replaced by version <strong><?php echo esc_html($done['to']); ?></strong> (<?php echo esc_html($done['source'] === 'upload' ? 'uploaded file' : 'update ' . $done['source']); ?>, <?php echo esc_html(wp_date('m/d/Y H:i', (int) $done['time'])); ?>). Now running: <strong><?php echo esc_html(CCDF_VERSION); ?></strong>. The update is recorded in the Audit Log.</div>
    <?php endif; ?>
    <p style="font-size:1.05rem;margin:0 0 10px;">Currently installed: <strong class="upd-installed">version <?php echo esc_html(CCDF_VERSION); ?></strong></p>
    <?php if (!$mods_ok): ?>
      <p class="alert-error">This site does not allow installing files (DISALLOW_FILE_MODS in wp-config.php), so the plugin cannot be updated here.</p>
    <?php else: ?>

    <?php if ($p): list($cls, $cmp) = self::cmp_label($p['version']); ?>
      <div class="upd-compare" style="border:1px solid var(--border);border-radius:8px;padding:12px 14px;margin-bottom:14px;">
        <h4 style="margin:0 0 8px;">Uploaded file &mdash; review before installing</h4>
        <table class="upd-table" style="width:100%;border-collapse:collapse;">
          <tr><th style="text-align:left;width:34%;">Installed version</th><td><?php echo esc_html(CCDF_VERSION); ?></td></tr>
          <tr><th style="text-align:left;">Uploaded version</th><td><strong class="upd-new"><?php echo esc_html($p['version']); ?></strong> &nbsp;<span class="badge upd-<?php echo esc_attr($cls); ?>"><?php echo esc_html($cmp); ?></span></td></tr>
          <tr><th style="text-align:left;">File</th><td><?php echo esc_html($p['filename']); ?> (<?php echo esc_html(size_format($p['size'])); ?>, <?php echo (int) $p['files']; ?> files)</td></tr>
          <?php if ($p['built']): ?><tr><th style="text-align:left;">Built</th><td><?php echo esc_html(wp_date('m/d/Y H:i', (int) $p['built'])); ?></td></tr><?php endif; ?>
          <tr><th style="text-align:left;">Author</th><td class="upd-author"><?php echo esc_html($p['author'] ?: '—'); ?></td></tr>
          <tr><th style="text-align:left;">Checksum (sha256)</th><td class="mono" style="font-size:.75rem;word-break:break-all;letter-spacing:0;"><?php echo esc_html($p['sha256']); ?></td></tr>
        </table>
        <?php if ($p['changelog'] !== ''): ?>
          <h4 style="margin:10px 0 4px;">What's new in <?php echo esc_html($p['version']); ?></h4>
          <div class="upd-changelog" style="white-space:pre-line;font-size:.9rem;"><?php echo esc_html($p['changelog']); ?></div>
        <?php endif; ?>
        <form method="post" action="<?php echo $form_action; ?>" style="margin-top:12px;" data-confirm="Install version <?php echo esc_attr($p['version']); ?> now, replacing version <?php echo esc_attr(CCDF_VERSION); ?>?">
          <?php CCDF_Admin::hidden('settings', 'upd_install'); ?>
          <label class="check"><input type="checkbox" name="upd_ack" value="1" required> I have reviewed this update and want to replace version <?php echo esc_html(CCDF_VERSION); ?> with version <?php echo esc_html($p['version']); ?>.</label>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
            <button type="submit">⬆️ Install version <?php echo esc_html($p['version']); ?></button>
          </div>
        </form>
        <form method="post" action="<?php echo $form_action; ?>" style="margin-top:8px;">
          <?php CCDF_Admin::hidden('settings', 'upd_cancel'); ?>
          <button type="submit" class="btn-secondary">✖ Cancel and remove the uploaded file</button>
        </form>
      </div>
    <?php endif; ?>

    <fieldset class="form-group" style="border:1px solid var(--border);border-radius:8px;padding:12px 14px;">
      <legend style="font-weight:700;padding:0 6px;">📦 Update from a file</legend>
      <form method="post" action="<?php echo $form_action; ?>" enctype="multipart/form-data">
        <?php CCDF_Admin::hidden('settings', 'upd_upload'); ?>
        <label for="upd_zip" style="font-weight:400;">Select the plugin zip ("Shift Logbook plugin (vX.Y.Z).zip")</label>
        <input type="file" id="upd_zip" name="upd_zip" accept=".zip,application/zip" required>
        <small class="muted" style="display:block;margin:4px 0 8px;">The file is checked and its version is shown here first. Nothing is installed until you confirm. Largest file this server accepts: <?php echo esc_html(size_format(wp_max_upload_size())); ?>.</small>
        <button type="submit" class="btn-secondary">📤 Upload and check</button>
      </form>
    </fieldset>

    <fieldset class="form-group" style="border:1px solid var(--border);border-radius:8px;padding:12px 14px;">
      <legend style="font-weight:700;padding:0 6px;">🔄 Update channel</legend>
      <?php if (CCDF_Updater::source() === ''): ?>
        <p class="muted" style="margin:0;">No update file address is set<?php echo ccdf_can_settings() ? ' (Settings &gt; Updates and staging, below)' : '; a site administrator sets it in Settings'; ?>.</p>
      <?php else: $e = CCDF_Updater::remote(); ?>
        <p style="margin:0 0 6px;">Channel: <strong><?php echo esc_html(CCDF_Updater::channel() === 'test' ? 'Test' : 'Stable'); ?></strong></p>
        <?php if (is_wp_error($e)): ?>
          <p class="alert-error" style="margin:6px 0;">⚠️ <?php echo esc_html($e->get_error_message()); ?></p>
        <?php else: list($cls, $cmp) = self::cmp_label((string) $e['version']); ?>
          <p style="margin:0 0 6px;">Offered on the channel: <strong class="upd-channel-ver">version <?php echo esc_html($e['version']); ?></strong><?php echo !empty($e['released']) ? ' &middot; released ' . esc_html($e['released']) : ''; ?><?php echo !empty($e['author']) ? ' &middot; by ' . esc_html($e['author']) : ''; ?> &nbsp;<span class="badge upd-<?php echo esc_attr($cls); ?>"><?php echo esc_html($cls === 'newer' ? 'Update available' : ($cls === 'same' ? 'Up to date' : 'Older than installed')); ?></span></p>
          <?php if (!empty($e['changelog'])): ?><div class="upd-changelog" style="font-size:.9rem;"><?php echo wp_kses_post((string) $e['changelog']); ?></div><?php endif; ?>
          <?php if ($cls === 'newer'): ?>
            <form method="post" action="<?php echo $form_action; ?>" style="margin-top:8px;" data-confirm="Install version <?php echo esc_attr($e['version']); ?> from the update channel now, replacing version <?php echo esc_attr(CCDF_VERSION); ?>?">
              <?php CCDF_Admin::hidden('settings', 'upd_channel'); ?>
              <label class="check"><input type="checkbox" name="upd_ack" value="1" required> I have reviewed this update and want to replace version <?php echo esc_html(CCDF_VERSION); ?> with version <?php echo esc_html($e['version']); ?>.</label>
              <button type="submit" style="margin-top:8px;">⬆️ Install version <?php echo esc_html($e['version']); ?> from the channel</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>
        <form method="post" action="<?php echo $form_action; ?>" style="margin-top:10px;">
          <?php CCDF_Admin::hidden('settings', 'check_updates'); ?>
          <button type="submit" class="btn-secondary">🔄 Check the channel now</button>
        </form>
      <?php endif; ?>
    </fieldset>
    <?php endif; ?>
  </div>
        <?php
        return (string) ob_get_clean();
    }
}
