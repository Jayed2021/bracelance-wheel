<?php
/**
 * Plugin Name: Bracelance Wheel
 * Description: Spin-the-wheel coupons for Bracelance: campaigns with dates, prizes and odds, one-use coupons made per win, limits per visitor, a spin log, and a daily clean-up of expired unused coupons. Draws the wheel on the shop's own pages (no storefront needed).
 * Version: 1.0.0
 * Author: Bracelance
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

// Every file the plugin needs. If any is missing (an update that stopped partway),
// only the updater loads and reinstalls the same version (same as Lunettes Wheel).
const BRACELANCE_WHEEL_FILES = ['campaigns.php', 'coupons.php', 'spins.php', 'admin.php', 'updater.php', 'refresh.php', 'frontend.php'];
const BRACELANCE_WHEEL_VERSION = '1.0.0';

$bracelance_wheel_missing = array_values(array_filter(BRACELANCE_WHEEL_FILES, static function (string $file): bool {
    return !is_readable(__DIR__ . '/' . $file);
}));
if ($bracelance_wheel_missing) {
    define('BRACELANCE_WHEEL_BROKEN', $bracelance_wheel_missing);
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p><strong>Bracelance Wheel is incomplete</strong> (missing: '
            . esc_html(implode(', ', BRACELANCE_WHEEL_BROKEN))
            . '). The wheel is off until it is repaired; it reinstalls itself within the hour.</p></div>';
    });
    if (is_readable(__DIR__ . '/updater.php')) {
        require_once __DIR__ . '/updater.php';
    }
    return;
}
unset($bracelance_wheel_missing);

foreach (BRACELANCE_WHEEL_FILES as $bracelance_wheel_file) {
    require_once __DIR__ . '/' . $bracelance_wheel_file;
}
unset($bracelance_wheel_file);

register_activation_hook(__FILE__, static function (): void {
    Bracelance_Wheel_Spins::install();
    Bracelance_Wheel_Campaigns::seed();
});
