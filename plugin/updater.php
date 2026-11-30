<?php
/**
 * Keeps Bracelance Wheel up to date: the same safe updater as Lunettes Wheel,
 * with its own names, lock and files.
 *
 * Every build of the bracelance-wheel repo (scripts/build-zip.mjs) publishes
 *   <source>/bracelance-wheel/bracelance-wheel.zip   and   <source>/bracelance-wheel/version.json
 * in public/. The source is Settings → Update source: wherever public/ is served
 * (for example a Vercel project for the repo, or later the Bracelance storefront).
 * Empty = no self-updates; install new versions by uploading the zip.
 *
 * Hourly, and right away on POST /wp-json/bracelance-wheel/v1/self-update (anyone may
 * ask: it can only install the newer official build). One update at a time
 * (database lock); the zip is checked against version.json's SHA-256, unpacked to a
 * hidden folder, every file checked, then the folders are swapped by renaming.
 */

defined('ABSPATH') || exit;

final class Bracelance_Wheel_Updater
{
    private const HOOK = 'bracelance_wheel_update_check';
    private const SLUG = 'bracelance-wheel';

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register_routes']);
        add_action(self::HOOK, [self::class, 'run']);
        add_action('init', static function (): void {
            if (!wp_next_scheduled(self::HOOK)) {
                wp_schedule_event(time() + 300, 'hourly', self::HOOK);
            }
        });
    }

    public static function register_routes(): void
    {
        register_rest_route('bracelance-wheel/v1', '/self-update', [
            'methods' => 'POST',
            'callback' => static function () {
                $result = self::run();
                return new WP_REST_Response($result, empty($result['error']) ? 200 : 500);
            },
            'permission_callback' => '__return_true',
        ]);
    }

    private static function storefront(): ?string
    {
        // The campaigns file may be missing while repairing a broken update: read the option directly.
        $s = get_option('bracelance_wheel_settings', []);
        $url = is_array($s) ? (string) ($s['update_source'] ?? '') : '';
        $url = preg_match('#^https://[^/\s]+$#', $url) ? untrailingslashit($url) : '';
        return $url !== '' ? $url : null;
    }

    private static function installed_version(): string
    {
        $data = get_file_data(__DIR__ . '/bracelance-wheel.php', ['Version' => 'Version']);
        return (string) ($data['Version'] ?? '0');
    }

    /** @return array{installed:string, available?:string, updated?:bool, error?:string} */
    public static function run(): array
    {
        $installed = self::installed_version();
        $base = self::storefront();
        if (!$base) {
            // Self-updates are off until Settings → Update source is set.
            return ['installed' => $installed];
        }
        // One update at a time, before any download.
        if (!self::lock()) {
            return ['installed' => $installed, 'error' => 'An update is already running.'];
        }
        try {
            return self::check_and_install($installed, $base);
        } finally {
            self::unlock();
        }
    }

    private const LOCK = 'bracelance_wheel_update_lock';

    /** Atomic: only one request can insert the row. A lock older than 10 minutes is stale. */
    private static function lock(): bool
    {
        global $wpdb;
        for ($try = 0; $try < 2; $try++) {
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::LOCK,
                (string) time()
            ));
            if ($inserted === 1) {
                return true;
            }
            $since = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK));
            if ($since > time() - 10 * MINUTE_IN_SECONDS) {
                return false;
            }
            self::unlock();
        }
        return false;
    }

    private static function unlock(): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, ['option_name' => self::LOCK]);
        wp_cache_delete(self::LOCK, 'options');
    }

    private static function check_and_install(string $installed, string $base): array
    {

        $meta = wp_remote_get($base . '/bracelance-wheel/version.json?' . time(), ['timeout' => 15]);
        $info = is_wp_error($meta) ? null : json_decode((string) wp_remote_retrieve_body($meta), true);
        $available = is_array($info) ? (string) ($info['version'] ?? '') : '';
        if ($available === '' || empty($info['sha256'])) {
            return ['installed' => $installed, 'error' => 'Could not read the update source\'s version.json.'];
        }
        // A copy with missing files reinstalls the same version.
        $repair = defined('BRACELANCE_WHEEL_BROKEN');
        if (version_compare($available, $installed, $repair ? '<' : '<=')) {
            return ['installed' => $installed, 'available' => $available, 'updated' => false];
        }

        $error = self::install($base . '/bracelance-wheel/bracelance-wheel.zip?' . rawurlencode($available), (string) $info['sha256'], $available);
        $result = ['installed' => $error ? $installed : $available, 'available' => $available, 'updated' => $error === null];
        if ($error) {
            $result['error'] = $error;
        } elseif (class_exists('Bracelance_Wheel_Refresh')) {
            // A new version can change what the wheel sends (0.3.0).
            Bracelance_Wheel_Refresh::queue();
        }
        update_option('bracelance_wheel_last_update', ['time' => gmdate('c')] + $result, false);
        return $result;
    }

    private static function install(string $url, string $sha256, string $version): ?string
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/plugin.php';

        if (!class_exists('ZipArchive')) {
            return 'PHP ZipArchive is not available.';
        }
        $file = download_url($url, 60);
        if (is_wp_error($file)) {
            return 'Download failed: ' . $file->get_error_message();
        }
        $plugins = dirname(__DIR__);
        $tag = gmdate('YmdHis') . '-' . wp_generate_password(6, false, false);
        // Hidden names: WordPress never lists folders starting with a dot as plugins.
        $fresh = $plugins . '/.' . self::SLUG . '-new-' . $tag;
        $old = $plugins . '/.' . self::SLUG . '-old-' . $tag;
        try {
            if (!hash_equals(strtolower($sha256), hash_file('sha256', $file))) {
                return 'The download does not match version.json.';
            }
            $zip = new ZipArchive();
            if ($zip->open($file) !== true) {
                return 'Not a zip file.';
            }
            // Only this plugin, nothing else; remember each file's size.
            $expected = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if (strpos($name, self::SLUG . '/') !== 0 || strpos($name, '..') !== false) {
                    $zip->close();
                    return 'Unexpected file in the zip: ' . $name;
                }
                if (substr($name, -1) !== '/') {
                    $expected[substr($name, strlen(self::SLUG) + 1)] = (int) $stat['size'];
                }
            }
            $header = (string) $zip->getFromName(self::SLUG . '/bracelance-wheel.php');
            if (!preg_match('/^\s*\*\s*Version:\s*' . preg_quote($version, '/') . '\s*$/m', $header)) {
                $zip->close();
                return 'The zip\'s version does not match version.json.';
            }
            $ok = $zip->extractTo($fresh);
            $zip->close();
            $new = $fresh . '/' . self::SLUG;
            if (!$ok) {
                return 'Could not unpack the zip.';
            }
            clearstatcache();
            foreach ($expected as $name => $size) {
                if (!is_file($new . '/' . $name) || filesize($new . '/' . $name) !== $size) {
                    return 'Unpacked copy is incomplete (' . $name . '); the installed plugin was left as it was.';
                }
            }

            // Swap: two renames on the same disk, each instant.
            if (!@rename(__DIR__, $old)) {
                return 'Could not move the installed plugin aside; it was left as it was.';
            }
            if (!@rename($new, __DIR__)) {
                @rename($old, __DIR__);
                return 'Could not move the new copy into place; the installed plugin was restored.';
            }
            // Servers that cache compiled PHP without checking file times must reload ours.
            if (function_exists('opcache_invalidate')) {
                foreach (glob(__DIR__ . '/*.php') ?: [] as $php) {
                    @opcache_invalidate($php, true);
                }
            }
            $plugin = self::SLUG . '/bracelance-wheel.php';
            if (!is_plugin_active($plugin)) {
                activate_plugin($plugin);
            }
            return null;
        } finally {
            @unlink($file);
            self::remove($fresh);
            // Never delete the only copy: the old one goes only when a plugin is in place.
            clearstatcache();
            if (is_file(__DIR__ . '/bracelance-wheel.php')) {
                self::remove($old);
            }
        }
    }

    /** Deletes a folder this updater made (only hidden bracelance-wheel-* folders). */
    private static function remove(string $dir): void
    {
        if (!is_dir($dir) || strpos(basename($dir), '.' . self::SLUG . '-') !== 0) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}

add_action('plugins_loaded', ['Bracelance_Wheel_Updater', 'boot'], 20);
