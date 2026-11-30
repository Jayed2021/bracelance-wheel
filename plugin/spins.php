<?php
/**
 * The storefront's wheel API and the spin log.
 *
 * Routes (namespace bracelance-wheel/v1), all called by the storefront's server:
 *   GET  /config  the running campaign as the wheel needs it, or {active:false}
 *   GET  /state   this visitor: spins left today, coupons won and not yet used
 *   POST /spin    pick a prize on the server, log it, make the coupon
 *   POST /claim   give the code for a win (with a phone number when the campaign asks)
 *   POST /reset   testing (needs the preview key): this visitor's spins stop counting
 *                 (rows kept with preview = 2, "reset (test)"), their unused coupons are deleted
 *
 * Who is spinning (all counted on the server):
 * - device: the httpOnly cookie bw_dev, made here on a shopper's first call
 *   (a future headless storefront can pass it as X-Wheel-Device instead);
 * - client: a second random id the browser keeps in localStorage (survives a cookie clear);
 * - account when signed in: the normal WordPress login (REST cookie + X-WP-Nonce),
 *   or, for a future headless storefront, a token in X-Wheel-Auth that the
 *   filter 'bracelance_wheel_user_from_token' turns into a user id; their billing phone too;
 * - IP, for a soft cap per day. The shopper's own address (REMOTE_ADDR). Only a
 *   request carrying the shared secret from Settings (X-Wheel-Secret, headless
 *   storefronts only) may name the shopper's IP (X-Wheel-Visitor-Ip).
 *   The log keeps a keyed hash of the IP, never the IP itself.
 * A spin counts against every id it carries: a new cookie alone doesn't give a new spin.
 *
 * "Try again" with "gives a free spin" on: the first "Try again" of the day doesn't
 * count. Preview (`?wheel=preview`: the preview key from Settings, or a signed-in
 * shop manager) works with the master switch off, shows campaigns that aren't running,
 * doesn't use up shoppers' spins and is capped at 30 spins per campaign per day.
 *
 * Table {prefix}bracelance_wheel_spins: one row per spin.
 */

defined('ABSPATH') || exit;

final class Bracelance_Wheel_Spins
{
    private const NS = 'bracelance-wheel/v1';
    private const DB_VERSION = '1';
    private const PREVIEW_CAP = 30;

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'bracelance_wheel_spins';
    }

    public static function boot(): void
    {
        if (get_option('bracelance_wheel_db') !== self::DB_VERSION) {
            self::install();
            Bracelance_Wheel_Campaigns::seed();
        }
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$t} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            campaign_id int(10) unsigned NOT NULL DEFAULT 0,
            created_gmt datetime NOT NULL,
            day date NOT NULL,
            device varchar(64) NOT NULL DEFAULT '',
            client varchar(64) NOT NULL DEFAULT '',
            ip_hash char(32) NOT NULL DEFAULT '',
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            phone varchar(16) NOT NULL DEFAULT '',
            slice tinyint(3) unsigned NOT NULL DEFAULT 0,
            prize varchar(120) NOT NULL DEFAULT '',
            type varchar(20) NOT NULL DEFAULT '',
            coupon_id bigint(20) unsigned NOT NULL DEFAULT 0,
            code varchar(40) NOT NULL DEFAULT '',
            expires_gmt datetime DEFAULT NULL,
            preview tinyint(1) NOT NULL DEFAULT 0,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY campaign_day (campaign_id, day),
            KEY device (device),
            KEY client (client),
            KEY phone (phone),
            KEY user_id (user_id),
            KEY ip_day (ip_hash, day)
        ) {$charset};");
        update_option('bracelance_wheel_db', self::DB_VERSION, false);
    }

    public static function register_routes(): void
    {
        $open = '__return_true';
        register_rest_route(self::NS, '/config', ['methods' => 'GET', 'callback' => [self::class, 'config'], 'permission_callback' => $open]);
        register_rest_route(self::NS, '/state', ['methods' => 'GET', 'callback' => [self::class, 'state'], 'permission_callback' => $open]);
        register_rest_route(self::NS, '/spin', ['methods' => 'POST', 'callback' => [self::class, 'spin'], 'permission_callback' => $open]);
        register_rest_route(self::NS, '/claim', ['methods' => 'POST', 'callback' => [self::class, 'claim'], 'permission_callback' => $open]);
        register_rest_route(self::NS, '/reset', ['methods' => 'POST', 'callback' => [self::class, 'reset'], 'permission_callback' => $open]);
    }

    /* ---------------- Who is asking ---------------- */

    private static function id(string $v): string
    {
        return preg_match('/^[A-Za-z0-9_\-]{16,64}$/', $v) ? $v : '';
    }

    private static function trusted(WP_REST_Request $r): bool
    {
        $secret = Bracelance_Wheel_Campaigns::settings()['secret'];
        $given = (string) $r->get_header('x-wheel-secret');
        return $secret !== '' && $given !== '' && hash_equals($secret, $given);
    }

    public const DEVICE_COOKIE = 'bw_dev';

    /**
     * This browser's device id: the bw_dev cookie, made (and sent back with this
     * answer) on first use. A headless storefront may pass its own as X-Wheel-Device.
     */
    public static function device(?WP_REST_Request $r = null, bool $make = true): string
    {
        $given = $r ? self::id((string) $r->get_header('x-wheel-device')) : '';
        if ($given !== '') {
            return $given;
        }
        $id = self::id((string) ($_COOKIE[self::DEVICE_COOKIE] ?? ''));
        if ($id !== '' || !$make || headers_sent()) {
            return $id;
        }
        $id = str_replace('-', '', wp_generate_uuid4());
        setcookie(self::DEVICE_COOKIE, $id, [
            'expires' => time() + 400 * DAY_IN_SECONDS,
            'path' => COOKIEPATH ?: '/',
            'domain' => COOKIE_DOMAIN ?: '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::DEVICE_COOKIE] = $id;
        return $id;
    }

    /** @return array{device:string, client:string, ip:string, user:int, phone:string, email:string, preview:bool, trusted:bool, manager:bool} */
    private static function visitor(WP_REST_Request $r, bool $make_device = true): array
    {
        $trusted = self::trusted($r);
        $ip = $trusted ? trim((string) $r->get_header('x-wheel-visitor-ip')) : '';
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) {
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        }
        // Signed in on this site: the REST API knows the user once the page sent its nonce.
        $user = get_current_user_id();
        $token = (string) $r->get_header('x-wheel-auth');
        if ($user <= 0 && $token !== '') {
            $user = max(0, (int) apply_filters('bracelance_wheel_user_from_token', 0, $token));
        }
        $phone = '';
        $email = '';
        $manager = false;
        if ($user > 0 && ($u = get_userdata($user))) {
            $phone = Bracelance_Wheel_Coupons::phone((string) get_user_meta($user, 'billing_phone', true));
            $email = (string) $u->user_email;
            $manager = user_can($u, 'manage_woocommerce');
        }
        $settings = Bracelance_Wheel_Campaigns::settings();
        $p = (string) $r->get_param('preview');
        $preview = $p !== '' && ((strlen($p) >= 16 && hash_equals($settings['preview_key'], $p)) || ($manager && $p === '1'));
        return [
            'device' => self::device($r, $make_device),
            'client' => self::id((string) $r->get_param('client')),
            'ip' => $ip === '' ? '' : substr(hash_hmac('sha256', $ip, wp_salt('auth')), 0, 32),
            'user' => $user,
            'phone' => $phone,
            'email' => $email,
            'preview' => $preview,
            'trusted' => $trusted,
            'manager' => $manager,
        ];
    }

    /**
     * The visitor of a normal page load (not a REST call): the device cookie, the
     * browser id the popup mirrors into the bw_cid cookie, and the signed-in user.
     * Used by the cart (auto-apply and "Won on the wheel"). Never makes a cookie.
     */
    public static function page_visitor(): array
    {
        $user = get_current_user_id();
        $phone = $user > 0 ? Bracelance_Wheel_Coupons::phone((string) get_user_meta($user, 'billing_phone', true)) : '';
        return [
            'device' => self::device(null, false),
            'client' => self::id((string) ($_COOKIE['bw_cid'] ?? '')),
            'ip' => '',
            'user' => $user,
            'phone' => $phone,
            'email' => '',
            'preview' => false,
            'trusted' => false,
            'manager' => false,
        ];
    }

    /** This visitor's wheel coupons that still work (not expired, not used), newest first. */
    public static function wallet(array $v): array
    {
        global $wpdb;
        if ($v['device'] === '' && $v['client'] === '' && $v['user'] <= 0) {
            return [];
        }
        $t = self::table();
        $mine = self::mine($v);
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE {$mine} AND preview = %d AND code <> '' AND created_gmt > %s ORDER BY id DESC LIMIT 20",
            $v['preview'] ? 1 : 0,
            gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS)
        ), ARRAY_A);
        $out = [];
        foreach ($rows as $row) {
            if ($row['type'] === 'retry' || strtotime($row['expires_gmt'] . ' UTC') <= time() || (int) $row['order_id'] > 0) {
                continue;
            }
            $coupon = new WC_Coupon((int) $row['coupon_id']);
            if (!$coupon->get_id() || $coupon->get_usage_count() > 0) {
                continue;
            }
            $out[] = self::coupon_out($row);
        }
        return $out;
    }

    private static function campaign_for(WP_REST_Request $r, array $v): ?array
    {
        if ($v['preview'] && (int) $r->get_param('campaign') > 0) {
            return Bracelance_Wheel_Campaigns::get((int) $r->get_param('campaign'));
        }
        if (!$v['preview'] && !Bracelance_Wheel_Campaigns::settings()['enabled']) {
            return null;
        }
        return Bracelance_Wheel_Campaigns::active();
    }

    private static function today(): string
    {
        return (new DateTimeImmutable('now', wp_timezone()))->format('Y-m-d');
    }

    private static function fail(string $code, string $message, int $status, array $extra = []): WP_REST_Response
    {
        return new WP_REST_Response(['code' => $code, 'message' => $message] + $extra, $status, ['Cache-Control' => 'no-store']);
    }

    private static function ok(array $data): WP_REST_Response
    {
        return new WP_REST_Response($data, 200, ['Cache-Control' => 'no-store']);
    }

    /** SQL matching every spin by this visitor (any of their ids). */
    private static function mine(array $v): string
    {
        global $wpdb;
        $or = [];
        if ($v['device'] !== '') {
            $or[] = $wpdb->prepare('device = %s', $v['device']);
        }
        if ($v['client'] !== '') {
            $or[] = $wpdb->prepare('client = %s', $v['client']);
        }
        if ($v['phone'] !== '') {
            $or[] = $wpdb->prepare('phone = %s', $v['phone']);
        }
        if ($v['user'] > 0) {
            $or[] = $wpdb->prepare('user_id = %d', $v['user']);
        }
        return $or ? '(' . implode(' OR ', $or) . ')' : '0';
    }

    /** Spins this visitor still has for this campaign right now. */
    private static function left(array $c, array $v): int
    {
        global $wpdb;
        $t = self::table();
        $today = self::today();
        if ($v['preview']) {
            $used = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE campaign_id = %d AND day = %s AND preview = 1", $c['id'], $today));
            return max(0, self::PREVIEW_CAP - $used);
        }
        $mine = self::mine($v);
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS n, SUM(type = 'retry') AS retries FROM {$t} WHERE campaign_id = %d AND day = %s AND preview = 0 AND {$mine}",
            $c['id'],
            $today
        ), ARRAY_A);
        $free = $c['rules']['retry_extra'] ? min(1, (int) ($row['retries'] ?? 0)) : 0;
        $left = $c['rules']['per_day'] - ((int) ($row['n'] ?? 0) - $free);
        if ($c['rules']['per_campaign'] > 0) {
            $all = $wpdb->get_row($wpdb->prepare(
                "SELECT COUNT(*) AS n, SUM(type = 'retry') AS retries FROM {$t} WHERE campaign_id = %d AND preview = 0 AND {$mine}",
                $c['id']
            ), ARRAY_A);
            $left = min($left, $c['rules']['per_campaign'] - ((int) ($all['n'] ?? 0) - ($c['rules']['retry_extra'] ? min(1, (int) ($all['retries'] ?? 0)) : 0)));
        }
        if ($c['rules']['ip_cap'] > 0 && $v['ip'] !== '') {
            $by_ip = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$t} WHERE ip_hash = %s AND day = %s AND campaign_id = %d AND preview = 0",
                $v['ip'],
                $today,
                $c['id']
            ));
            if ($by_ip >= $c['rules']['ip_cap']) {
                return 0;
            }
        }
        // Belt and braces: whatever the rule combination above works out to, a shopper
        // can never be shown more spins than today's per-day limit allows.
        return max(0, min($left, $c['rules']['per_day']));
    }

    /** Server-side pick: odds by weight, among prizes still in stock. */
    private static function pick(array $c, bool $preview): ?int
    {
        global $wpdb;
        $t = self::table();
        $total = [];
        $day = [];
        if (!$preview) {
            foreach ((array) $wpdb->get_results($wpdb->prepare(
                "SELECT slice, COUNT(*) AS n, SUM(day = %s) AS today FROM {$t} WHERE campaign_id = %d AND preview = 0 AND type <> 'retry' GROUP BY slice",
                self::today(),
                $c['id']
            ), ARRAY_A) as $row) {
                $total[(int) $row['slice']] = (int) $row['n'];
                $day[(int) $row['slice']] = (int) $row['today'];
            }
        }
        $weights = [];
        foreach ($c['prizes'] as $i => $p) {
            $w = $p['weight'];
            if ($p['type'] !== 'retry') {
                if ($p['stock_total'] > 0 && ($total[$i] ?? 0) >= $p['stock_total']) {
                    $w = 0;
                }
                if ($p['stock_day'] > 0 && ($day[$i] ?? 0) >= $p['stock_day']) {
                    $w = 0;
                }
            }
            $weights[$i] = $w;
        }
        $sum = array_sum($weights);
        if ($sum <= 0) {
            // Everything ran out: land on a "Try again" slice if there is one.
            foreach ($c['prizes'] as $i => $p) {
                if ($p['type'] === 'retry') {
                    return $i;
                }
            }
            return null;
        }
        $r = random_int(1, $sum);
        foreach ($weights as $i => $w) {
            $r -= $w;
            if ($w > 0 && $r <= 0) {
                return $i;
            }
        }
        return null;
    }

    private static function min_spend(int $coupon_id): int
    {
        $coupon = new WC_Coupon($coupon_id);
        return (int) round((float) $coupon->get_minimum_amount());
    }

    private static function coupon_out(array $row): array
    {
        return [
            'spin' => (int) $row['id'],
            'title' => (string) $row['prize'],
            'code' => (string) $row['code'],
            'expires' => $row['expires_gmt'] ? gmdate('c', strtotime($row['expires_gmt'] . ' UTC')) : null,
            'min' => self::min_spend((int) $row['coupon_id']),
        ];
    }

    /* ---------------- Routes ---------------- */

    public static function config(WP_REST_Request $r): WP_REST_Response
    {
        // Asked on every page load by the loader: no device cookie needed for this.
        $v = self::visitor($r, false);
        $c = self::campaign_for($r, $v);
        if (!$c || !$c['prizes']) {
            return self::ok(['active' => false, 'preview' => $v['preview'], 'trusted' => $v['trusted']]);
        }
        return self::ok(['active' => true, 'preview' => $v['preview'], 'trusted' => $v['trusted'], 'campaign' => Bracelance_Wheel_Campaigns::public_view($c)]);
    }

    public static function state(WP_REST_Request $r): WP_REST_Response
    {
        $v = self::visitor($r);
        $c = self::campaign_for($r, $v);
        if (!$c) {
            return self::ok(['active' => false]);
        }
        if ($v['device'] === '' && $v['client'] === '') {
            return self::fail('bracelance_wheel_who', 'Please reload the page.', 400);
        }
        return self::ok(self::state_for($c, $v));
    }

    private static function state_for(array $c, array $v): array
    {
        global $wpdb;
        $t = self::table();
        $mine = self::mine($v);
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t} WHERE {$mine} AND preview = %d AND created_gmt > %s ORDER BY id DESC LIMIT 20",
            $v['preview'] ? 1 : 0,
            gmdate('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS)
        ), ARRAY_A);
        $coupons = [];
        $pending = [];
        $today = self::today();
        foreach ($rows as $row) {
            if ($row['type'] === 'retry') {
                continue;
            }
            if ($row['code'] !== '') {
                if (strtotime($row['expires_gmt'] . ' UTC') <= time() || (int) $row['order_id'] > 0) {
                    continue;
                }
                $coupon = new WC_Coupon((int) $row['coupon_id']);
                if (!$coupon->get_id() || $coupon->get_usage_count() > 0) {
                    continue;
                }
                $coupons[] = self::coupon_out($row);
            } elseif ($row['day'] === $today && (int) $row['campaign_id'] === $c['id']) {
                $pending[] = ['spin' => (int) $row['id'], 'title' => (string) $row['prize']];
            }
        }
        return [
            'active' => true,
            'campaign' => $c['id'],
            'left' => self::left($c, $v),
            'coupons' => $coupons,
            'pending' => $pending,
            'signedIn' => $v['user'] > 0,
            'knownPhone' => $v['phone'] !== '',
        ];
    }

    public static function spin(WP_REST_Request $r): WP_REST_Response
    {
        global $wpdb;
        $v = self::visitor($r);
        $c = self::campaign_for($r, $v);
        if (!$c || !$c['prizes']) {
            return self::fail('bracelance_wheel_off', 'The wheel is resting right now.', 404);
        }
        if ((int) $r->get_param('campaign') !== $c['id']) {
            return self::fail('bracelance_wheel_changed', 'The wheel has changed. Please reload the page.', 409);
        }
        if ($v['device'] === '' && $v['client'] === '') {
            return self::fail('bracelance_wheel_who', 'Please reload the page.', 400);
        }
        $given = Bracelance_Wheel_Coupons::phone((string) $r->get_param('phone'));
        if ((string) $r->get_param('phone') !== '' && $given === '') {
            return self::fail('bracelance_wheel_phone', 'Please enter a Bangladesh mobile number, like 01712-345678.', 400);
        }
        $phone = $v['phone'] !== '' ? $v['phone'] : $given;
        if ($c['rules']['phone'] === 'before_spin' && $phone === '') {
            return self::fail('bracelance_wheel_phone', 'Please enter your phone number to spin.', 400);
        }
        $v['phone'] = $phone; // a number given here counts too

        $locked = (int) $wpdb->get_var("SELECT GET_LOCK('bracelance_wheel_spin', 5)") === 1;
        try {
            if (self::left($c, $v) <= 0) {
                return self::fail('bracelance_wheel_used_up', 'No spins left today.', 429, ['state' => self::state_for($c, $v)]);
            }
            $slice = self::pick($c, $v['preview']);
            if ($slice === null) {
                return self::fail('bracelance_wheel_empty', 'All prizes are gone for today. Please come back tomorrow.', 410);
            }
            $prize = $c['prizes'][$slice];
            $wpdb->insert(self::table(), [
                'campaign_id' => $c['id'],
                'created_gmt' => gmdate('Y-m-d H:i:s'),
                'day' => self::today(),
                'device' => $v['device'],
                'client' => $v['client'],
                'ip_hash' => $v['ip'],
                'user_id' => $v['user'],
                'phone' => $phone,
                'slice' => $slice,
                'prize' => $prize['title'],
                'type' => $prize['type'],
                'preview' => $v['preview'] ? 1 : 0,
            ]);
            $spin_id = (int) $wpdb->insert_id;
            if ($spin_id <= 0) {
                return self::fail('bracelance_wheel_error', 'Something went wrong. Please try again.', 500);
            }
        } finally {
            if ($locked) {
                $wpdb->query("SELECT RELEASE_LOCK('bracelance_wheel_spin')");
            }
        }

        $out = [
            'spin' => $spin_id,
            'slice' => $slice,
            'title' => $prize['title'],
            'retry' => $prize['type'] === 'retry',
            'needPhone' => false,
        ];
        if ($prize['type'] !== 'retry') {
            // Shown before the code is claimed ("Min. order ৳…"); the coupon itself says the final word.
            $out['min'] = (int) $prize['min_spend'];
        }
        if ($prize['type'] !== 'retry') {
            $known = $phone !== '' || $v['user'] > 0;
            if ($c['rules']['phone'] === 'before_code' && !$known) {
                $out['needPhone'] = true;
            } else {
                try {
                    $out += self::issue($c, $prize, $spin_id, $v + ['phone' => $phone]);
                } catch (Throwable $e) {
                    return self::fail('bracelance_wheel_error', 'We could not make your coupon. Please try again.', 500);
                }
            }
        }
        $out['left'] = self::left($c, $v);
        return self::ok($out);
    }

    /** Makes the coupon for a logged win, notes it on the row, and enforces the coupon cap. */
    private static function issue(array $c, array $prize, int $spin_id, array $v): array
    {
        global $wpdb;
        $made = Bracelance_Wheel_Coupons::create($c, $prize, $spin_id, ['user' => $v['user'], 'phone' => $v['phone'], 'email' => $v['email']], $v['preview']);
        $wpdb->update(self::table(), [
            'coupon_id' => $made['id'],
            'code' => $made['code'],
            'expires_gmt' => gmdate('Y-m-d H:i:s', $made['expires']),
            'phone' => $v['phone'],
        ], ['id' => $spin_id]);
        self::enforce_coupon_cap($v, (int) $made['id']);
        return ['code' => $made['code'], 'expires' => gmdate('c', $made['expires']), 'min' => self::min_spend($made['id'])];
    }

    /**
     * Keeps this visitor's unused coupon count at or under Settings' cap (default 3):
     * when the coupon just granted (`$keep_id`) would put them over it, the oldest
     * still-valid unused one is retired for good (same mechanism as the daily
     * clean-up — the coupon is gone everywhere, not just hidden from the list), so
     * the newest win always survives and nothing floats around unseen but still
     * spendable. Preview spins are exempt (they already have their own 30/day cap
     * and clean up on their own schedule).
     */
    private static function enforce_coupon_cap(array $v, int $keep_id): void
    {
        $cap = Bracelance_Wheel_Campaigns::settings()['coupon_cap'];
        if ($cap <= 0 || $v['preview']) {
            return;
        }
        global $wpdb;
        $t = self::table();
        $mine = self::mine($v);
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, coupon_id FROM {$t} WHERE {$mine} AND preview = 0 AND code <> '' AND order_id = 0 AND expires_gmt > %s ORDER BY id ASC",
            gmdate('Y-m-d H:i:s')
        ), ARRAY_A);
        $unused = [];
        foreach ($rows as $row) {
            $coupon_id = (int) $row['coupon_id'];
            if ($coupon_id <= 0) {
                continue;
            }
            $coupon = new WC_Coupon($coupon_id);
            if ($coupon->get_id() && $coupon->get_usage_count() === 0) {
                $unused[] = $coupon_id;
            }
        }
        $excess = count($unused) - $cap;
        for ($i = 0; $i < $excess; $i++) {
            if ($unused[$i] !== $keep_id) {
                Bracelance_Wheel_Coupons::void($unused[$i]);
            }
        }
    }

    /**
     * POST /reset?preview=<key>&client=<id>: gives a test visitor their spins back.
     * Every spin by this device / browser id / account (shopper spins and preview spins)
     * is marked preview = 2: no count, no list, no prize stock reads it, but the Spin
     * log keeps it. Their wheel coupons not used in an order are deleted. Needs the
     * preview key (or a signed-in shop manager with preview=1).
     */
    public static function reset(WP_REST_Request $r): WP_REST_Response
    {
        global $wpdb;
        $v = self::visitor($r);
        if (!$v['preview']) {
            return self::fail('bracelance_wheel_reset', 'This reset link no longer works. Copy a fresh one from wp-admin → Bracelance Wheel → Settings → Testing.', 403);
        }
        if ($v['device'] === '' && $v['client'] === '' && $v['user'] === 0) {
            return self::fail('bracelance_wheel_who', 'Please reload the page.', 400);
        }
        $t = self::table();
        $mine = self::mine($v);
        $rows = (array) $wpdb->get_results("SELECT id, coupon_id, order_id FROM {$t} WHERE {$mine} AND preview IN (0, 1)", ARRAY_A);
        $deleted = 0;
        foreach ($rows as $row) {
            $coupon_id = (int) $row['coupon_id'];
            if ($coupon_id <= 0 || (int) $row['order_id'] > 0) {
                continue;
            }
            $coupon = new WC_Coupon($coupon_id);
            if ($coupon->get_id() && $coupon->get_usage_count() === 0) {
                Bracelance_Wheel_Coupons::void($coupon_id);
                $deleted++;
            }
        }
        if ($rows) {
            $wpdb->query("UPDATE {$t} SET preview = 2 WHERE {$mine} AND preview IN (0, 1)");
        }
        return self::ok(['reset' => count($rows), 'couponsDeleted' => $deleted]);
    }

    public static function claim(WP_REST_Request $r): WP_REST_Response
    {
        global $wpdb;
        $v = self::visitor($r);
        $id = (int) $r->get_param('spin');
        $row = $id > 0 ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id), ARRAY_A) : null;
        $owner = $row && (($v['device'] !== '' && $row['device'] === $v['device']) || ($v['client'] !== '' && $row['client'] === $v['client']) || ($v['user'] > 0 && (int) $row['user_id'] === $v['user']));
        if (!$row || !$owner || $row['type'] === 'retry') {
            return self::fail('bracelance_wheel_claim', 'We could not find that win. Please reload the page.', 404);
        }
        $c = Bracelance_Wheel_Campaigns::get((int) $row['campaign_id']);
        $prize = $c['prizes'][(int) $row['slice']] ?? null;
        if (!$c || !$prize) {
            return self::fail('bracelance_wheel_claim', 'This wheel has ended.', 410);
        }
        $given = Bracelance_Wheel_Coupons::phone((string) $r->get_param('phone'));
        if ((string) $r->get_param('phone') !== '' && $given === '') {
            return self::fail('bracelance_wheel_phone', 'Please enter a Bangladesh mobile number, like 01712-345678.', 400);
        }
        $phone = $v['phone'] !== '' ? $v['phone'] : $given;

        if ($row['code'] !== '') {
            // Already made (phone Optional): add the number now if one was given.
            if ($phone !== '' && $row['phone'] === '') {
                Bracelance_Wheel_Coupons::bind_phone((int) $row['coupon_id'], $phone);
                $wpdb->update(self::table(), ['phone' => $phone], ['id' => $id]);
            }
            return self::ok(self::coupon_out($row));
        }
        if ($c['rules']['phone'] === 'before_code' && $phone === '' && $v['user'] <= 0) {
            return self::fail('bracelance_wheel_phone', 'Please enter your phone number to get the code.', 400);
        }
        if (strtotime($row['created_gmt'] . ' UTC') < time() - DAY_IN_SECONDS) {
            return self::fail('bracelance_wheel_claim', 'This win has expired.', 410);
        }
        try {
            // The full visitor record (device/client ids included), not a stripped-down
            // one, so issue() can find this visitor's other unused coupons for the cap.
            $made = self::issue($c, $prize, $id, array_merge($v, ['phone' => $phone, 'preview' => (bool) $row['preview']]));
        } catch (Throwable $e) {
            return self::fail('bracelance_wheel_error', 'We could not make your coupon. Please try again.', 500);
        }
        return self::ok(['spin' => $id, 'title' => $row['prize']] + $made);
    }
}

add_action('plugins_loaded', ['Bracelance_Wheel_Spins', 'boot'], 20);
