<?php
/**
 * The wheel on the shop's own pages (no separate storefront):
 *
 * - A tiny loader on every page but checkout and order-received. It asks
 *   GET bracelance-wheel/v1/config and only when a campaign is running (or the
 *   address is a preview/reset link) loads the popup: assets/wheel.js + wheel.css,
 *   built from ui/ in this repo. The page tells the popup what kind of
 *   page it is (home, shop, product, cart, other) for the campaign's page rules.
 * - The cart: a won coupon goes into the cart by itself once the shopper tapped
 *   "Shop with my coupon" for it (cookie bw_arm, written by the popup) and the cart
 *   reaches its minimum; only into a cart without a coupon, and once per code
 *   (cookie bw_auto), so a shopper who removes it keeps it removed. Same rules as
 *   the Lunettes bag.
 * - "Won on the wheel" above the cart totals: the shopper's unused wheel coupons,
 *   each with Apply (or how much more to add).
 *
 * Who the shopper is here: the device cookie (bw_dev), the browser id the popup
 * mirrors into bw_cid, and the signed-in account.
 */

defined('ABSPATH') || exit;

final class Bracelance_Wheel_Frontend
{
    private const HANDLE = 'bracelance-wheel-loader';

    public static function boot(): void
    {
        add_action('wp_enqueue_scripts', [self::class, 'enqueue'], 20);
        add_action('wp_loaded', [self::class, 'handle_apply_link'], 25);
        add_action('wp_loaded', [self::class, 'auto_apply'], 30);
        add_action('woocommerce_ajax_added_to_cart', [self::class, 'auto_apply'], 20);
        add_action('woocommerce_before_cart_totals', [self::class, 'render_cart_box'], 5);
    }

    /** The kind of page, for the campaign's "where it shows" rules. */
    private static function page_kind(): string
    {
        if (is_front_page()) {
            return 'home';
        }
        if (function_exists('is_cart') && is_cart()) {
            return 'cart';
        }
        if (function_exists('is_product') && is_product()) {
            return 'product';
        }
        if (function_exists('is_shop') && (is_shop() || is_product_taxonomy())) {
            return 'shop';
        }
        return 'other';
    }

    private static function asset(string $file): string
    {
        $path = __DIR__ . '/assets/' . $file;
        $ver = is_readable($path) ? (string) filemtime($path) : BRACELANCE_WHEEL_VERSION;
        return add_query_arg('ver', BRACELANCE_WHEEL_VERSION . '.' . $ver, plugins_url('assets/' . $file, __FILE__));
    }

    public static function enqueue(): void
    {
        if (is_admin() || (function_exists('is_checkout') && is_checkout()) || (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-received'))) {
            return;
        }
        $data = [
            'api' => esc_url_raw(rest_url('bracelance-wheel/v1/')),
            // Only signed-in shoppers need it (WordPress then knows who spins). Guests: none.
            'nonce' => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'ajax' => admin_url('admin-ajax.php'),
            'page' => self::page_kind(),
            'shop' => function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/'),
            'css' => self::asset('wheel.css'),
            'js' => self::asset('wheel.js'),
        ];
        wp_register_script(self::HANDLE, false, [], BRACELANCE_WHEEL_VERSION, true);
        wp_enqueue_script(self::HANDLE);
        wp_add_inline_script(self::HANDLE, 'window.BracelanceWheelData=' . wp_json_encode($data) . ';' . self::loader_js());
    }

    /** Loads the popup only when there is something to show. */
    private static function loader_js(): string
    {
        return <<<'JS'
(function(){var d=window.BracelanceWheelData;if(!d||window.__bwLoader)return;window.__bwLoader=1;
function load(c){window.__bwPrefetched=c||null;var l=document.createElement('link');l.rel='stylesheet';l.href=d.css;document.head.appendChild(l);var s=document.createElement('script');s.src=d.js;s.async=true;document.head.appendChild(s);}
var want=/[?&]wheel=(preview|reset|off)(&|$)/.test(location.search);try{if(sessionStorage.getItem('lw_preview')||sessionStorage.getItem('lw_reset_note'))want=true;}catch(e){}
if(want)return load(null);
if(!window.fetch)return;
fetch(d.api+'config',{credentials:'omit',cache:'no-store',headers:{Accept:'application/json'}}).then(function(r){return r.ok?r.json():null;}).then(function(c){if(c&&c.active)load(c);}).catch(function(){});
})();
JS;
    }

    /* ---------------- Cart ---------------- */

    /** @return string[] lower-case codes from a cookie the popup writes (bw_arm, bw_auto). */
    private static function codes(string $cookie): array
    {
        $raw = strtolower(rawurldecode((string) ($_COOKIE[$cookie] ?? '')));
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static function ($c) {
            return $c !== '' && preg_match('/^[a-z0-9\-_]{3,40}$/', $c);
        }));
    }

    private static function mark_tried(string $code): void
    {
        $all = self::codes('bw_auto');
        $all[] = strtolower($code);
        $value = implode(',', array_slice(array_values(array_unique($all)), -20));
        $_COOKIE['bw_auto'] = $value;
        if (!headers_sent()) {
            setcookie('bw_auto', $value, [
                'expires' => time() + 400 * DAY_IN_SECONDS,
                'path' => '/',
                'secure' => is_ssl(),
                'httponly' => false,
                'samesite' => 'Lax',
            ]);
        }
    }

    private static function cart_ready(): bool
    {
        if (!Bracelance_Wheel_Campaigns::settings()['enabled']) {
            return false;
        }
        return function_exists('WC') && WC()->cart && !WC()->cart->is_empty() && !WC()->cart->get_applied_coupons();
    }

    /** The cart total the coupon's minimum is checked against (as shown to the shopper). */
    private static function subtotal(): float
    {
        WC()->cart->calculate_totals();
        return (float) WC()->cart->get_displayed_subtotal();
    }

    /** "Shop with my coupon" → into the cart by itself once it qualifies. */
    public static function auto_apply(): void
    {
        if ((is_admin() && !wp_doing_ajax()) || (defined('REST_REQUEST') && REST_REQUEST) || !self::cart_ready()) {
            return;
        }
        $armed = self::codes('bw_arm');
        if (!$armed) {
            return;
        }
        $tried = self::codes('bw_auto');
        $subtotal = null;
        foreach (Bracelance_Wheel_Spins::wallet(Bracelance_Wheel_Spins::page_visitor()) as $c) {
            $code = strtolower($c['code']);
            if (!in_array($code, $armed, true) || in_array($code, $tried, true)) {
                continue;
            }
            $subtotal = $subtotal ?? self::subtotal();
            if ($c['min'] > 0 && $subtotal < $c['min']) {
                continue;
            }
            self::mark_tried($code);
            WC()->cart->apply_coupon($c['code']);
            return;
        }
    }

    /** Apply from the "Won on the wheel" box (a link, so it works without JavaScript). */
    public static function handle_apply_link(): void
    {
        if (empty($_GET['bw_apply']) || is_admin()) {
            return;
        }
        $code = strtolower(sanitize_text_field(wp_unslash((string) $_GET['bw_apply'])));
        $back = function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/');
        if (!wp_verify_nonce((string) ($_GET['_bwnonce'] ?? ''), 'bw_apply') || !function_exists('WC') || !WC()->cart) {
            wp_safe_redirect($back);
            exit;
        }
        foreach (Bracelance_Wheel_Spins::wallet(Bracelance_Wheel_Spins::page_visitor()) as $c) {
            if (strtolower($c['code']) === $code) {
                // Chosen by hand: never added again by itself after a removal.
                self::mark_tried($code);
                WC()->cart->apply_coupon($c['code']);
                break;
            }
        }
        wp_safe_redirect($back);
        exit;
    }

    public static function render_cart_box(): void
    {
        if (!self::cart_ready()) {
            return;
        }
        $list = Bracelance_Wheel_Spins::wallet(Bracelance_Wheel_Spins::page_visitor());
        if (!$list) {
            return;
        }
        $subtotal = self::subtotal();
        $nonce = wp_create_nonce('bw_apply');
        echo '<div class="bw-cart-coupons" style="margin:0 0 1.2em;padding:12px;border:1px solid #e6e6e6;border-radius:8px">';
        echo '<p style="margin:0 0 8px;font-size:12px;letter-spacing:.1em;text-transform:uppercase;color:#666">Won on the wheel</p>';
        foreach ($list as $c) {
            $short = (int) max(0, ceil($c['min'] - $subtotal));
            echo '<div style="display:flex;align-items:center;gap:10px;padding:8px 0;border-top:1px solid #f0f0f0">';
            echo '<div style="flex:1;min-width:0"><strong style="display:block;font-size:14px">' . esc_html($c['title']) . '</strong>'
                . '<span style="font-size:12px;letter-spacing:.05em;text-transform:uppercase;color:#666">' . esc_html($c['code'])
                . ($c['min'] > 0 ? ' · Min. ৳' . esc_html(number_format_i18n($c['min'])) : '') . '</span></div>';
            if ($short > 0) {
                echo '<span style="font-size:12px;color:#333;text-align:right">Add ৳' . esc_html(number_format_i18n($short)) . ' more</span>';
            } else {
                $url = add_query_arg(['bw_apply' => rawurlencode($c['code']), '_bwnonce' => $nonce], function_exists('wc_get_cart_url') ? wc_get_cart_url() : home_url('/'));
                echo '<a class="button primary is-small" style="margin:0" href="' . esc_url($url) . '">Apply</a>';
            }
            echo '</div>';
        }
        echo '</div>';
    }
}

add_action('plugins_loaded', ['Bracelance_Wheel_Frontend', 'boot'], 20);
