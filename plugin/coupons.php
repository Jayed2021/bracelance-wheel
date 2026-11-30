<?php
/**
 * Coupons made per win, the checkout check, and the clean-up.
 *
 * Every win gets its own WooCommerce coupon: single use, individual use (no
 * stacking), an exact expiry time, the prize's minimum spend, and meta:
 *   _bracelance_wheel       campaign id
 *   _bracelance_wheel_spin  spin id (the log row)
 *   _bracelance_wheel_bind  ['user' => id, 'phone' => '01…', 'email' => '…'] (what it is bound to)
 * "Copy an existing coupon" prizes copy the named coupon's discount settings
 * (like the old Coupon Wheel's templates) and then apply the rules above.
 *
 * Bound coupons: at checkout (storefront Store API checkout and the WordPress
 * checkout) the order must match one of the bound things: the signed-in account,
 * the billing phone, or the billing email. Unbound coupons (phone Off, guest) only
 * have the single-use limit.
 *
 * Clean-up: once a day, wheel coupons that expired unused more than N days ago
 * (Settings, default 7) are deleted for good, 200 per run (another run follows in
 * 5 minutes while there are more). Used ones stay, for the reports. No other
 * coupon is ever touched: only those with _bracelance_wheel meta.
 */

defined('ABSPATH') || exit;

final class Bracelance_Wheel_Coupons
{
    private const CLEANUP = 'bracelance_wheel_cleanup';
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function boot(): void
    {
        add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'check_store_api'], 50, 2);
        add_action('woocommerce_after_checkout_validation', [self::class, 'check_classic'], 50, 2);
        add_action('woocommerce_checkout_order_processed', [self::class, 'link_order'], 20, 1);
        add_action('woocommerce_store_api_checkout_order_processed', [self::class, 'link_order'], 20, 1);
        add_action(self::CLEANUP, [self::class, 'cleanup']);
        add_action('init', static function (): void {
            if (!wp_next_scheduled(self::CLEANUP)) {
                // 04:00 Dhaka (22:00 UTC), a quiet hour.
                $next = strtotime('tomorrow 22:00 UTC') ?: time() + DAY_IN_SECONDS;
                if ($next - time() > DAY_IN_SECONDS) {
                    $next -= DAY_IN_SECONDS;
                }
                wp_schedule_event($next, 'daily', self::CLEANUP);
            }
        });
    }

    /** 01712345678 / +8801712345678 / 1712345678 → 01712345678, else ''. */
    public static function phone(string $raw): string
    {
        $d = (string) preg_replace('/\D/', '', $raw);
        if (strpos($d, '880') === 0) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 10 && $d[0] === '1') {
            $d = '0' . $d;
        }
        return preg_match('/^01[3-9]\d{8}$/', $d) ? $d : '';
    }

    public static function mask_phone(string $p): string
    {
        return strlen($p) === 11 ? substr($p, 0, 3) . '•••••' . substr($p, -3) : $p;
    }

    private static function new_code(string $prefix): string
    {
        for ($try = 0; $try < 20; $try++) {
            $code = $prefix;
            for ($i = 0; $i < 6; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            if (!wc_get_coupon_id_by_code($code)) {
                return $code;
            }
        }
        throw new RuntimeException('Could not make a unique coupon code.');
    }

    /**
     * Makes the winner's coupon.
     * @return array{id:int, code:string, expires:int}
     */
    public static function create(array $campaign, array $prize, int $spin_id, array $bind, bool $preview = false): array
    {
        $coupon = new WC_Coupon();
        $code = self::new_code($campaign['prefix']);
        $coupon->set_code($code);

        if ($prize['type'] === 'template' && $prize['template'] !== '' && ($tid = wc_get_coupon_id_by_code($prize['template']))) {
            $t = new WC_Coupon($tid);
            $coupon->set_discount_type($t->get_discount_type());
            $coupon->set_amount($t->get_amount());
            $coupon->set_free_shipping($t->get_free_shipping());
            $coupon->set_product_ids($t->get_product_ids());
            $coupon->set_excluded_product_ids($t->get_excluded_product_ids());
            $coupon->set_product_categories($t->get_product_categories());
            $coupon->set_excluded_product_categories($t->get_excluded_product_categories());
            $coupon->set_exclude_sale_items($t->get_exclude_sale_items() || $prize['exclude_sale']);
            $coupon->set_maximum_amount($t->get_maximum_amount());
            $coupon->set_limit_usage_to_x_items($t->get_limit_usage_to_x_items());
            $min = max((float) $t->get_minimum_amount(), (float) $prize['min_spend']);
        } else {
            switch ($prize['type']) {
                case 'percent':
                    $coupon->set_discount_type('percent');
                    $coupon->set_amount($prize['value']);
                    break;
                case 'free_shipping':
                    $coupon->set_discount_type('fixed_cart');
                    $coupon->set_amount(0);
                    $coupon->set_free_shipping(true);
                    break;
                default:
                    $coupon->set_discount_type('fixed_cart');
                    $coupon->set_amount($prize['value']);
            }
            $coupon->set_exclude_sale_items($prize['exclude_sale']);
            $min = (float) $prize['min_spend'];
        }

        $expires = time() + Bracelance_Wheel_Campaigns::lifetime($prize);
        $coupon->set_minimum_amount(max(Bracelance_Wheel_Campaigns::MIN_SPEND, $min));
        $coupon->set_individual_use(true);
        $coupon->set_usage_limit(1);
        $coupon->set_usage_limit_per_user(1);
        $coupon->set_date_expires($expires);
        $coupon->set_description(sprintf(
            'Bracelance Wheel%s: %s · %s · spin #%d',
            $preview ? ' (preview)' : '',
            $campaign['name'],
            $prize['title'],
            $spin_id
        ));
        $coupon->update_meta_data('_bracelance_wheel', (string) $campaign['id']);
        $coupon->update_meta_data('_bracelance_wheel_spin', (string) $spin_id);
        $coupon->update_meta_data('_bracelance_wheel_bind', self::clean_bind($bind));
        $id = (int) $coupon->save();
        if ($id <= 0) {
            throw new RuntimeException('Could not save the coupon.');
        }
        return ['id' => $id, 'code' => $coupon->get_code(), 'expires' => $expires];
    }

    public static function clean_bind(array $b): array
    {
        $email = strtolower(trim((string) ($b['email'] ?? '')));
        return [
            'user' => max(0, (int) ($b['user'] ?? 0)),
            'phone' => self::phone((string) ($b['phone'] ?? '')),
            // Phone-only accounts carry the bridge's placeholder (…@no-email.invalid).
            'email' => is_email($email) && substr($email, -strlen('.invalid')) !== '.invalid' ? $email : '',
        ];
    }

    /**
     * Retires a wheel coupon for good (same mechanism as the daily clean-up):
     * force-deletes the WooCommerce coupon post, so it stops working everywhere,
     * not just dropped from what the storefront shows.
     */
    public static function void(int $coupon_id): void
    {
        if ($coupon_id > 0 && get_post_type($coupon_id) === 'shop_coupon') {
            wp_delete_post($coupon_id, true);
        }
    }

    /** Adds a phone number to a coupon's binding (claim after the spin). */
    public static function bind_phone(int $coupon_id, string $phone): void
    {
        $coupon = new WC_Coupon($coupon_id);
        if (!$coupon->get_id()) {
            return;
        }
        $bind = (array) $coupon->get_meta('_bracelance_wheel_bind');
        $bind['phone'] = $phone;
        $coupon->update_meta_data('_bracelance_wheel_bind', self::clean_bind($bind));
        $coupon->save();
    }

    /* ---------------- Checkout ---------------- */

    /**
     * @param string[] $codes
     * @return string|null why the order can't use one of them
     */
    private static function mismatch(array $codes, int $user, string $phone, string $email): ?string
    {
        $phone = self::phone($phone);
        $email = strtolower(trim($email));
        foreach ($codes as $code) {
            $id = wc_get_coupon_id_by_code((string) $code);
            if (!$id || get_post_meta($id, '_bracelance_wheel', true) === '') {
                continue;
            }
            $bind = self::clean_bind((array) get_post_meta($id, '_bracelance_wheel_bind', true));
            if (!$bind['user'] && $bind['phone'] === '' && $bind['email'] === '') {
                continue;
            }
            $ok = ($bind['user'] && $user === $bind['user'])
                || ($bind['phone'] !== '' && $phone === $bind['phone'])
                || ($bind['email'] !== '' && $email === $bind['email']);
            if (!$ok) {
                $upper = strtoupper((string) $code);
                return $bind['phone'] !== ''
                    ? sprintf('Coupon %s works only with the phone number it was won with (%s).', $upper, self::mask_phone($bind['phone']))
                    : sprintf('Coupon %s works only with the account it was won with. Please sign in.', $upper);
            }
        }
        return null;
    }

    /** Storefront checkout (Store API). Throwing here refuses the order with this message. */
    public static function check_store_api($order, $request): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        $codes = $order->get_coupon_codes();
        if (!$codes) {
            return;
        }
        $why = self::mismatch($codes, (int) $order->get_customer_id(), (string) $order->get_billing_phone(), (string) $order->get_billing_email());
        if ($why !== null && class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('bracelance_wheel_coupon', $why, 400);
        }
    }

    /** WordPress's own checkout. */
    public static function check_classic($data, $errors): void
    {
        if (!function_exists('WC') || !WC()->cart || !$errors instanceof WP_Error) {
            return;
        }
        $why = self::mismatch(
            WC()->cart->get_applied_coupons(),
            get_current_user_id(),
            (string) ($data['billing_phone'] ?? ''),
            (string) ($data['billing_email'] ?? '')
        );
        if ($why !== null) {
            $errors->add('bracelance_wheel_coupon', $why);
        }
    }

    /** Notes which order used a wheel coupon (for the reports). */
    public static function link_order($order): void
    {
        $order = is_numeric($order) ? wc_get_order((int) $order) : $order;
        if (!$order instanceof WC_Order) {
            return;
        }
        global $wpdb;
        foreach ($order->get_coupon_codes() as $code) {
            $id = wc_get_coupon_id_by_code((string) $code);
            $spin = $id ? (int) get_post_meta($id, '_bracelance_wheel_spin', true) : 0;
            if ($spin > 0) {
                $wpdb->update(Bracelance_Wheel_Spins::table(), ['order_id' => $order->get_id()], ['id' => $spin]);
            }
        }
    }

    /* ---------------- Clean-up ---------------- */

    /** @return int coupons deleted */
    public static function cleanup(): int
    {
        global $wpdb;
        $days = Bracelance_Wheel_Campaigns::settings()['cleanup_days'];
        $before = time() - $days * DAY_IN_SECONDS;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} w ON w.post_id = p.ID AND w.meta_key = '_bracelance_wheel'
             JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = 'date_expires'
             LEFT JOIN {$wpdb->postmeta} u ON u.post_id = p.ID AND u.meta_key = 'usage_count'
             WHERE p.post_type = 'shop_coupon' AND e.meta_value <> '' AND CAST(e.meta_value AS UNSIGNED) < %d
               AND COALESCE(CAST(u.meta_value AS UNSIGNED), 0) = 0
             LIMIT 200",
            $before
        ));
        $n = 0;
        foreach ($ids as $id) {
            if (wp_delete_post((int) $id, true)) {
                $n++;
            }
        }
        if (count($ids) === 200) {
            wp_schedule_single_event(time() + 5 * MINUTE_IN_SECONDS, self::CLEANUP);
        }
        update_option('bracelance_wheel_last_cleanup', ['time' => gmdate('c'), 'deleted' => $n], false);
        return $n;
    }
}

add_action('plugins_loaded', ['Bracelance_Wheel_Coupons', 'boot'], 20);
