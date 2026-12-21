<?php
/**
 * Updates from the Plugins screen, like any other plugin.
 *
 * The plugin reads an update file (JSON) from the address set in Admin Panel > Settings > Updates:
 *   {
 *     "name": "CCDF Shift Logbook",
 *     "stable": { "version": "3.6.0", "download_url": "https://.../Shift Logbook plugin (v3.6.0).zip",
 *                 "sha256": "<checksum of the zip>", "requires": "6.0", "requires_php": "7.4",
 *                 "tested": "6.8", "released": "2026-12-06", "changelog": "<ul><li>...</li></ul>" },
 *     "test":   { ...same fields; the version offered to a staging site on the Test channel... }
 *   }
 * The zip is downloaded from the same folder as the update file: only the file name in "download_url" is used,
 * so the folder is set by the address in Settings > Updates and staging.
 * When the channel's version is newer than this one, WordPress shows "Update now". The downloaded zip
 * must match "sha256" or the update is refused (nothing is changed).
 */
if (!defined('ABSPATH')) {
    exit;
}

class CCDF_Updater
{
    const CACHE = 'ccdf_update_info';
    const SLUG  = 'ccdf-shift-logbook';

    public static function init()
    {
        add_filter('pre_set_site_transient_update_plugins', array(__CLASS__, 'inject'));
        add_filter('plugins_api', array(__CLASS__, 'info'), 20, 3);
        add_filter('upgrader_pre_download', array(__CLASS__, 'verified_download'), 10, 4);
        add_action('upgrader_process_complete', function () {
            delete_site_transient(self::CACHE);
        });
    }

    public static function basename()
    {
        return plugin_basename(CCDF_FILE);
    }

    /** Update address and channel (Settings). */
    public static function source()
    {
        return trim((string) CCDF_Settings::opt('update_url'));
    }

    public static function channel()
    {
        return CCDF_Settings::opt('update_channel') === 'test' ? 'test' : 'stable';
    }

    /**
     * The update file's entry for this site's channel (cached 6 hours): array(version, download_url, ...)
     * or WP_Error. $fresh skips the cache.
     */
    public static function remote($fresh = false)
    {
        $url = self::source();
        if ($url === '') {
            return new WP_Error('ccdf_update', 'No update address is set.');
        }
        $data = $fresh ? false : get_site_transient(self::CACHE);
        if (!is_array($data) || ($data['_url'] ?? '') !== $url) {
            $res = wp_remote_get($url, array('timeout' => 10, 'headers' => array('Accept' => 'application/json', 'Cache-Control' => 'no-cache')));
            if (is_wp_error($res)) {
                return new WP_Error('ccdf_update', 'Could not reach the update address: ' . $res->get_error_message());
            }
            if ((int) wp_remote_retrieve_response_code($res) !== 200) {
                return new WP_Error('ccdf_update', 'The update address answered ' . (int) wp_remote_retrieve_response_code($res) . ' (expected 200).');
            }
            $data = json_decode((string) wp_remote_retrieve_body($res), true);
            if (!is_array($data)) {
                return new WP_Error('ccdf_update', 'The update file is not valid JSON.');
            }
            $data['_url'] = $url;
            set_site_transient(self::CACHE, $data, 6 * HOUR_IN_SECONDS);
        }
        $e = $data[self::channel()] ?? ($data['stable'] ?? null);
        if (!is_array($e) || empty($e['version']) || empty($e['download_url'])) {
            return new WP_Error('ccdf_update', 'The update file has no "' . self::channel() . '" version with a download address.');
        }
        // The zip is always taken from the same folder as the update file (the address in Settings >
        // Updates and staging); only its file name is read from the update file.
        $e['download_url'] = self::zip_url($url, (string) $e['download_url']);
        if (apply_filters('ccdf_update_require_https', true) && stripos((string) $e['download_url'], 'https://') !== 0) {
            return new WP_Error('ccdf_update', 'The download address must start with https://.');
        }
        $e['name'] = (string) ($data['name'] ?? 'CCDF Shift Logbook');
        return $e;
    }

    /** The zip's address: the update file's folder + the zip's file name (URL-encoded once). */
    public static function zip_url($update_url, $download_url)
    {
        $path = (string) parse_url($download_url, PHP_URL_PATH);
        $name = rawurldecode(basename($path !== '' ? $path : $download_url));
        $base = preg_replace('#[?\#].*$#', '', $update_url);
        $dir  = substr($base, 0, strrpos($base, '/') + 1);
        return $dir . rawurlencode($name);
    }

    /** Adds this plugin to WordPress's list of available updates when the update file has a newer version. */
    public static function inject($transient)
    {
        if (!is_object($transient) || self::source() === '') {
            return $transient;
        }
        $e = self::remote();
        if (is_wp_error($e)) {
            return $transient;
        }
        $item = (object) array(
            'id'           => self::source(),
            'slug'         => self::SLUG,
            'plugin'       => self::basename(),
            'new_version'  => (string) $e['version'],
            'url'          => '',
            'package'      => (string) $e['download_url'],
            'requires'     => (string) ($e['requires'] ?? ''),
            'requires_php' => (string) ($e['requires_php'] ?? ''),
            'tested'       => (string) ($e['tested'] ?? ''),
            'icons'        => array(),
        );
        if (version_compare((string) $e['version'], CCDF_VERSION, '>')) {
            $transient->response[self::basename()] = $item;
            unset($transient->no_update[self::basename()]);
        } else {
            $transient->no_update[self::basename()] = $item;
            unset($transient->response[self::basename()]);
        }
        return $transient;
    }

    /** "View version details" on the Plugins screen. */
    public static function info($result, $action, $args)
    {
        if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        $e = self::remote();
        if (is_wp_error($e)) {
            return $result;
        }
        return (object) array(
            'name'          => $e['name'],
            'slug'          => self::SLUG,
            'version'       => (string) $e['version'],
            'author'        => 'Jim Duda',
            'requires'      => (string) ($e['requires'] ?? ''),
            'requires_php'  => (string) ($e['requires_php'] ?? ''),
            'tested'        => (string) ($e['tested'] ?? ''),
            'last_updated'  => (string) ($e['released'] ?? ''),
            'download_link' => (string) $e['download_url'],
            'sections'      => array(
                'changelog'   => wp_kses_post((string) ($e['changelog'] ?? 'See the plugin readme.')),
                'description' => 'Electronic shift logbook with the Booking Intake, Central Control and RHU Roster modules.',
            ),
        );
    }

    /** Downloads the update and refuses it unless it matches the checksum in the update file. */
    public static function verified_download($reply, $package, $upgrader, $hook_extra = array())
    {
        if ($reply !== false || self::source() === '' || ($hook_extra['plugin'] ?? '') !== self::basename()) {
            return $reply;
        }
        $e = self::remote();
        if (is_wp_error($e) || $package !== $e['download_url']) {
            return $reply;
        }
        $want = strtolower(trim((string) ($e['sha256'] ?? '')));
        if (!preg_match('/^[a-f0-9]{64}$/', $want)) {
            return new WP_Error('ccdf_update', 'The update file has no valid "sha256" checksum for this download, so the update was not installed.');
        }
        if (!function_exists('download_url')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $tmp = download_url($package, 300);
        if (is_wp_error($tmp)) {
            return $tmp;
        }
        if (!hash_equals($want, (string) hash_file('sha256', $tmp))) {
            @unlink($tmp);
            return new WP_Error('ccdf_update', 'The downloaded update does not match its checksum, so it was not installed. Nothing was changed.');
        }
        return $tmp;
    }
}
