<?php
/**
 * Campaigns, prizes and site settings.
 *
 * Campaigns live in one option (`bracelance_wheel_campaigns`, id => campaign). A shop
 * has a handful, so one option is simpler than a post type. What a campaign has:
 * - name, enabled, dates (local time, empty = no date), priority, default flag;
 * - look: game (dial / arc), button (tab / pill / peek), sheet (light / dark),
 *   theme (one of PRESET_THEMES or "custom", step 2), title and sub-title;
 * - customTheme (only when theme === "custom"): background (colour/gradient/
 *   image), 3 slice colours, 2 text colours, a pointer/hub colour, an effect,
 *   and an optional heading/sub override — the matching colours/effect/motif
 *   for every other theme id live in the storefront's src/lib/wheel-themes.ts,
 *   which this file's PRESET_THEMES registry only has enough of (label,
 *   category, a fixed MM-DD date pair where one exists) to validate ids and
 *   suggest campaign dates in the admin picker;
 * - prizes (up to 12 slices): label (big + small line), type, value, odds weight,
 *   stock (total / per day, 0 = unlimited), minimum spend (new prizes start
 *   at ৳650), coupon lifetime, exclude sale items, hero (stand-out slice);
 * - rules: spins per day / per campaign per visitor, soft IP cap, "try again" gives
 *   a free spin, what to show when spins run out, phone number setting;
 * - show: pages, open by itself (after X s / exit intent), page views before it
 *   shows, days to stay away after the shopper closes it.
 *
 * Which campaign runs: the enabled dated campaign whose dates include now (highest
 * priority, then newest); none: the enabled default campaign; none: no wheel.
 * Settings (`bracelance_wheel_settings`): the master switch (off by default), the
 * preview key and the clean-up delay.
 */

defined('ABSPATH') || exit;

final class Bracelance_Wheel_Campaigns
{
    public const OPTION = 'bracelance_wheel_campaigns';
    public const SETTINGS = 'bracelance_wheel_settings';
    /** Lowest minimum spend a prize may have (Lunettes has a ৳650 shop rule; Bracelance has none). */
    public const MIN_SPEND = 0;
    /** Minimum spend a new prize starts with (change it per prize). */
    public const DEFAULT_MIN_SPEND = 650;
    public const MAX_PRIZES = 12;

    public const TYPES = [
        'amount' => '৳ off',
        'percent' => '% off',
        'free_shipping' => 'Free delivery',
        'template' => 'Copy an existing coupon',
        'retry' => 'Try again / nothing',
    ];

    public const EFFECTS = ['none', 'snow', 'lanterns', 'confetti', 'petals', 'leaves', 'rain', 'sparkles'];

    /**
     * Theme presets (step 2). id => [label, category, start/end as "MM-DD" or
     * null when the date moves (lunar, "4th Friday", a wrapped year end, …) —
     * those show in the admin without touching the campaign's Start/End. The
     * actual colours/decoration/effect for each id live in the storefront's
     * src/lib/wheel-themes.ts (ported from the approved design artifact); this
     * table is only metadata for validation and the admin's date-autofill.
     */
    public const PRESET_THEMES = [
        'default' => ['label' => 'Default (site look)', 'category' => 'Default', 'start' => null, 'end' => null, 'heading' => 'Spin for a coupon', 'sub' => 'One spin per person. Every slice but one is a prize.'],
        'ramadan' => ['label' => 'Ramadan', 'category' => 'Religious', 'start' => null, 'end' => null, 'heading' => 'Ramadan hours', 'sub' => 'One spin a day during Ramadan.'],
        'eid-fitr' => ['label' => 'Eid-ul-Fitr', 'category' => 'Religious', 'start' => null, 'end' => null, 'heading' => 'Eid treats', 'sub' => 'A little something for Eid.'],
        'eid-adha' => ['label' => 'Eid-ul-Adha', 'category' => 'Religious', 'start' => null, 'end' => null, 'heading' => 'Eid-ul-Adha offers', 'sub' => 'Spin for an Eid gift.'],
        'durga-puja' => ['label' => 'Durga Puja', 'category' => 'Religious', 'start' => null, 'end' => null, 'heading' => 'Pujo specials', 'sub' => 'Shubho Pujo — spin for a festive coupon.'],
        'boishakh' => ['label' => 'Pohela Boishakh', 'category' => 'National', 'start' => '04-14', 'end' => '04-14', 'heading' => 'Pohela Boishakh', 'sub' => 'Shuvo Noboborsho — new year savings.'],
        'independence-day' => ['label' => 'Independence Day', 'category' => 'National', 'start' => '03-26', 'end' => '03-26', 'heading' => 'Independence Day', 'sub' => 'Shadhinota Dibosh savings.'],
        'victory-day' => ['label' => 'Victory Day', 'category' => 'National', 'start' => '12-16', 'end' => '12-16', 'heading' => 'Victory Day', 'sub' => 'Bijoy Dibosh savings.'],
        'falgun' => ['label' => 'Pohela Falgun', 'category' => 'National', 'start' => '02-13', 'end' => '02-13', 'heading' => 'Pohela Falgun', 'sub' => "Falgun's here — new season, new frames."],
        'valentines' => ['label' => "Valentine's Day", 'category' => 'Shopping', 'start' => '02-14', 'end' => '02-14', 'heading' => "Valentine's Day", 'sub' => 'Spin for a sweetheart deal.'],
        '11-11' => ['label' => '11.11', 'category' => 'Shopping', 'start' => '11-11', 'end' => '11-11', 'heading' => '11.11 Mega Sale', 'sub' => 'One day only.'],
        '12-12' => ['label' => '12.12', 'category' => 'Shopping', 'start' => '12-12', 'end' => '12-12', 'heading' => '12.12 Sale', 'sub' => 'Year-end savings.'],
        'black-friday' => ['label' => 'Black Friday', 'category' => 'Shopping', 'start' => null, 'end' => null, 'heading' => 'Black Friday', 'sub' => "The year's biggest spins."],
        'cyber-monday' => ['label' => 'Cyber Monday', 'category' => 'Shopping', 'start' => null, 'end' => null, 'heading' => 'Cyber Monday', 'sub' => 'Online-only spins.'],
        'summer' => ['label' => 'Summer', 'category' => 'Season', 'start' => '06-01', 'end' => '08-31', 'heading' => 'Summer sale', 'sub' => "Sun's out — frames for it."],
        'monsoon' => ['label' => 'Monsoon (Borsha)', 'category' => 'Season', 'start' => '06-01', 'end' => '09-30', 'heading' => 'Monsoon sale', 'sub' => 'Borsha offers while it pours.'],
        'fall' => ['label' => 'Fall', 'category' => 'Season', 'start' => '10-01', 'end' => '11-30', 'heading' => 'Fall sale', 'sub' => 'Warmer light, new frames.'],
        'winter' => ['label' => 'Winter', 'category' => 'Season', 'start' => null, 'end' => null, 'heading' => 'Winter sale', 'sub' => 'Cosy-season offers.'],
        'new-year' => ['label' => 'New Year', 'category' => 'Season', 'start' => null, 'end' => null, 'heading' => 'New Year', 'sub' => 'A fresh spin for a fresh year.'],
        'mothers-day' => ['label' => "Mother's Day", 'category' => 'Other', 'start' => null, 'end' => null, 'heading' => "Mother's Day", 'sub' => 'For the one who sees everything first.'],
        'fathers-day' => ['label' => "Father's Day", 'category' => 'Other', 'start' => null, 'end' => null, 'heading' => "Father's Day", 'sub' => "A frame he'll actually wear."],
        'campus' => ['label' => 'Back to campus', 'category' => 'Other', 'start' => null, 'end' => null, 'heading' => 'Back to campus', 'sub' => 'New term, new look.'],
        'anniversary' => ['label' => 'Bracelance anniversary', 'category' => 'Other', 'start' => null, 'end' => null, 'heading' => 'Bracelance anniversary', 'sub' => 'Celebrating with you.'],
        'christmas' => ['label' => 'Christmas', 'category' => 'Other', 'start' => '12-25', 'end' => '12-25', 'heading' => 'Christmas', 'sub' => "Season's savings."],
    ];

    /* ---------------- Settings ---------------- */

    public static function settings(): array
    {
        $s = get_option(self::SETTINGS, []);
        $s = is_array($s) ? $s : [];
        $s += ['enabled' => false, 'preview_key' => '', 'cleanup_days' => 7, 'coupon_cap' => 3, 'storefront_url' => '', 'secret' => '', 'update_source' => ''];
        if ($s['preview_key'] === '') {
            $s['preview_key'] = wp_generate_password(16, false, false);
            update_option(self::SETTINGS, $s, false);
        }
        $s['enabled'] = (bool) $s['enabled'];
        $s['cleanup_days'] = max(1, (int) $s['cleanup_days']);
        // Most unused coupons one shopper can hold at once. 0 = no cap (the old,
        // uncapped behaviour). A new win beyond this retires the oldest to make room.
        $s['coupon_cap'] = max(0, (int) $s['coupon_cap']);
        // Only for a future headless storefront (none yet): where it lives and the
        // secret it shares with this plugin. Empty = the wheel runs inside WordPress.
        $s['storefront_url'] = preg_match('#^https://[^/\s]+$#', (string) $s['storefront_url']) ? (string) $s['storefront_url'] : '';
        $s['secret'] = (string) $s['secret'];
        // Where updates come from (an https address serving /bracelance-wheel/version.json).
        $s['update_source'] = preg_match('#^https://[^/\s]+$#', (string) $s['update_source']) ? (string) $s['update_source'] : '';
        return $s;
    }

    /** Where shoppers see the wheel: the headless storefront when one is set, else this site. */
    public static function shop_url(): string
    {
        $s = self::settings();
        return $s['storefront_url'] !== '' ? $s['storefront_url'] : untrailingslashit(home_url());
    }

    public static function save_settings(array $s): void
    {
        update_option(self::SETTINGS, array_merge(self::settings(), $s), false);
    }

    /* ---------------- Campaigns ---------------- */

    /** @return array<int, array> */
    public static function all(): array
    {
        $all = get_option(self::OPTION, []);
        if (!is_array($all)) {
            return [];
        }
        $out = [];
        foreach ($all as $id => $c) {
            if (is_array($c)) {
                $out[(int) $id] = self::normalize(['id' => (int) $id] + $c);
            }
        }
        ksort($out);
        return $out;
    }

    public static function get(int $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    public static function save(array $c): int
    {
        $all = get_option(self::OPTION, []);
        $all = is_array($all) ? $all : [];
        $id = (int) ($c['id'] ?? 0);
        if ($id <= 0) {
            $id = $all ? max(array_map('intval', array_keys($all))) + 1 : 1;
        }
        $c['id'] = $id;
        $c = self::normalize($c);
        // Only one default campaign.
        if ($c['is_default']) {
            foreach ($all as $other => $oc) {
                if ((int) $other !== $id && is_array($oc)) {
                    $all[$other]['is_default'] = false;
                }
            }
        }
        $all[$id] = $c;
        update_option(self::OPTION, $all, false);
        return $id;
    }

    public static function delete(int $id): void
    {
        $all = get_option(self::OPTION, []);
        if (is_array($all) && isset($all[$id])) {
            unset($all[$id]);
            update_option(self::OPTION, $all, false);
        }
    }

    /** The first campaign, on activation: the 8 prizes of the approved design. */
    public static function seed(): void
    {
        if (self::all()) {
            return;
        }
        $p = static function (string $big, string $small, string $title, string $type, float $value, int $weight, array $more = []): array {
            return array_merge(['big' => $big, 'small' => $small, 'title' => $title, 'type' => $type, 'value' => $value, 'weight' => $weight], $more);
        };
        self::save([
            'name' => 'Default wheel',
            'enabled' => true,
            'is_default' => true,
            'prizes' => [
                $p('৳100', 'off', '৳100 off your order', 'amount', 100, 3, ['hero' => true]),
                $p('5%', 'off', '5% off your order', 'percent', 5, 20),
                $p('Free', 'delivery', 'Free delivery', 'free_shipping', 0, 20),
                $p('৳50', 'off', '৳50 off your order', 'amount', 50, 22),
                $p('Try', 'again', 'Try again', 'retry', 0, 10),
                $p('10%', 'off', '10% off your order', 'percent', 10, 8),
                $p('Free', 'delivery', 'Free delivery', 'free_shipping', 0, 7),
                $p('৳50', 'off', '৳50 off your order', 'amount', 50, 10),
            ],
        ]);
    }

    public static function defaults(): array
    {
        return [
            'id' => 0,
            'name' => 'New campaign',
            'enabled' => false,
            'is_default' => false,
            'starts' => '',
            'ends' => '',
            'priority' => 10,
            'prefix' => 'BW-',
            'look' => [
                'game' => 'dial',
                'button' => 'tab',
                'sheet' => 'light',
                'theme' => 'default',
                'title' => 'Spin for a coupon',
                'subtitle' => 'One spin per person. Every slice but one is a prize.',
                'terms' => '',
            ],
            'customTheme' => self::custom_theme_defaults(),
            'prizes' => [],
            'rules' => [
                'per_day' => 1,
                'per_campaign' => 0,
                'ip_cap' => 20,
                'retry_extra' => true,
                'used_up' => 'today',
                'phone' => 'before_code',
                'mobile_spin' => 'both',
            ],
            'show' => [
                'home' => true,
                'shop' => true,
                'product' => false,
                'cart' => false,
                'auto' => 'off',
                'delay' => 8,
                'views' => 1,
                'snooze_days' => 7,
            ],
        ];
    }

    public static function custom_theme_defaults(): array
    {
        return [
            'bg_type' => 'gradient',
            'bg_color' => '#111111',
            'bg_color2' => '#1c1c1c',
            'bg_image_id' => 0,
            'sheet_text' => '#ffffff',
            'sheet_muted' => '#b7b7b7',
            'slice_a' => '#111111',
            'slice_b' => '#e9e9e6',
            'hero' => '#caa44a',
            'slice_text' => '#ffffff',
            'hero_text' => '#111111',
            'ring' => '#caa44a',
            'hub_text' => '#111111',
            'effect' => 'none',
            'heading' => '',
            'sub' => '',
        ];
    }

    /** Resolves a saved custom theme into the CSS shape the storefront expects (lib/wheel-themes.ts CustomTheme). */
    public static function custom_theme_payload(array $ct): array
    {
        $background = '#111111';
        if ($ct['bg_type'] === 'image' && $ct['bg_image_id'] > 0) {
            $url = wp_get_attachment_image_url($ct['bg_image_id'], 'large');
            if ($url) {
                $background = "url('" . esc_url_raw($url) . "') center/cover no-repeat";
            }
        } elseif ($ct['bg_type'] === 'gradient') {
            $background = 'linear-gradient(160deg,' . $ct['bg_color'] . ',' . $ct['bg_color2'] . ')';
        } else {
            $background = $ct['bg_color'];
        }
        return [
            'background' => $background,
            'sheetText' => $ct['sheet_text'],
            'sheetMuted' => $ct['sheet_muted'],
            'sliceA' => $ct['slice_a'],
            'sliceB' => $ct['slice_b'],
            'hero' => $ct['hero'],
            'sliceText' => $ct['slice_text'],
            'heroText' => $ct['hero_text'],
            'ring' => $ct['ring'],
            'hubBg' => $ct['hero'],
            'hubText' => $ct['hub_text'],
            'effect' => $ct['effect'],
            'heading' => $ct['heading'] !== '' ? $ct['heading'] : null,
            'sub' => $ct['sub'] !== '' ? $ct['sub'] : null,
        ];
    }

    /** WCAG relative luminance / contrast ratio — a server-side sanity floor; the admin page's live JS check is the same formula. */
    public static function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6 || !ctype_xdigit($hex)) {
            return 0.0;
        }
        [$r, $g, $b] = array_map(static function (string $c): float {
            $v = hexdec($c) / 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, [substr($hex, 0, 2), substr($hex, 2, 2), substr($hex, 4, 2)]);
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    public static function contrast(string $hex1, string $hex2): float
    {
        $l1 = self::luminance($hex1) + 0.05;
        $l2 = self::luminance($hex2) + 0.05;
        return max($l1, $l2) / min($l1, $l2);
    }

    public static function prize_defaults(): array
    {
        return [
            'big' => '',
            'small' => '',
            'title' => '',
            'type' => 'amount',
            'value' => 0,
            'template' => '',
            'weight' => 10,
            'stock_total' => 0,
            'stock_day' => 0,
            'min_spend' => self::DEFAULT_MIN_SPEND,
            'lifetime' => 48,
            'unit' => 'hours',
            'exclude_sale' => false,
            'hero' => false,
        ];
    }

    /** Fills gaps and clamps every value; used on read and on save. */
    public static function normalize(array $c): array
    {
        $d = self::defaults();
        $out = [
            'id' => (int) ($c['id'] ?? 0),
            'name' => sanitize_text_field((string) ($c['name'] ?? $d['name'])) ?: $d['name'],
            'enabled' => !empty($c['enabled']),
            'is_default' => !empty($c['is_default']),
            'starts' => self::datetime((string) ($c['starts'] ?? '')),
            'ends' => self::datetime((string) ($c['ends'] ?? '')),
            'priority' => (int) ($c['priority'] ?? $d['priority']),
            'prefix' => strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', (string) ($c['prefix'] ?? $d['prefix']))) ?: 'BW-',
        ];
        $out['prefix'] = substr($out['prefix'], 0, 8);

        $look = (array) ($c['look'] ?? []);
        $themeId = (string) ($look['theme'] ?? 'default');
        $out['look'] = [
            'game' => in_array($look['game'] ?? '', ['dial', 'arc'], true) ? $look['game'] : 'dial',
            'button' => in_array($look['button'] ?? '', ['tab', 'pill', 'peek'], true) ? $look['button'] : 'tab',
            'sheet' => in_array($look['sheet'] ?? '', ['light', 'dark'], true) ? $look['sheet'] : 'light',
            'theme' => $themeId === 'custom' || array_key_exists($themeId, self::PRESET_THEMES) ? $themeId : 'default',
            'title' => sanitize_text_field((string) ($look['title'] ?? $d['look']['title'])) ?: $d['look']['title'],
            'subtitle' => sanitize_text_field((string) ($look['subtitle'] ?? $d['look']['subtitle'])),
            'terms' => sanitize_text_field((string) ($look['terms'] ?? '')),
        ];

        $ct = (array) ($c['customTheme'] ?? []) + self::custom_theme_defaults();
        $hex = static function ($v, string $fallback): string {
            $v = is_string($v) ? sanitize_hex_color($v) : null;
            return $v ?: $fallback;
        };
        $d2 = self::custom_theme_defaults();
        $out['customTheme'] = [
            'bg_type' => in_array($ct['bg_type'] ?? '', ['color', 'gradient', 'image'], true) ? $ct['bg_type'] : 'gradient',
            'bg_color' => $hex($ct['bg_color'] ?? null, $d2['bg_color']),
            'bg_color2' => $hex($ct['bg_color2'] ?? null, $d2['bg_color2']),
            'bg_image_id' => absint($ct['bg_image_id'] ?? 0),
            'sheet_text' => $hex($ct['sheet_text'] ?? null, $d2['sheet_text']),
            'sheet_muted' => $hex($ct['sheet_muted'] ?? null, $d2['sheet_muted']),
            'slice_a' => $hex($ct['slice_a'] ?? null, $d2['slice_a']),
            'slice_b' => $hex($ct['slice_b'] ?? null, $d2['slice_b']),
            'hero' => $hex($ct['hero'] ?? null, $d2['hero']),
            'slice_text' => $hex($ct['slice_text'] ?? null, $d2['slice_text']),
            'hero_text' => $hex($ct['hero_text'] ?? null, $d2['hero_text']),
            'ring' => $hex($ct['ring'] ?? null, $d2['ring']),
            'hub_text' => $hex($ct['hub_text'] ?? null, $d2['hub_text']),
            'effect' => in_array($ct['effect'] ?? '', self::EFFECTS, true) ? $ct['effect'] : 'none',
            'heading' => sanitize_text_field((string) ($ct['heading'] ?? '')),
            'sub' => sanitize_text_field((string) ($ct['sub'] ?? '')),
        ];

        $prizes = [];
        foreach (array_slice(array_values((array) ($c['prizes'] ?? [])), 0, self::MAX_PRIZES) as $p) {
            if (!is_array($p)) {
                continue;
            }
            $p += self::prize_defaults();
            $type = array_key_exists($p['type'], self::TYPES) ? $p['type'] : 'amount';
            $big = sanitize_text_field((string) $p['big']);
            if ($big === '' && $type !== 'retry' && (float) $p['value'] <= 0 && $type !== 'free_shipping' && $type !== 'template') {
                continue; // an empty row from the form
            }
            $prizes[] = [
                'big' => $big,
                'small' => sanitize_text_field((string) $p['small']),
                'title' => sanitize_text_field((string) $p['title']) ?: trim($big . ' ' . sanitize_text_field((string) $p['small'])),
                'type' => $type,
                'value' => max(0, min($type === 'percent' ? 100 : 100000, round((float) $p['value'], 2))),
                'template' => sanitize_text_field((string) $p['template']),
                'weight' => max(0, (int) $p['weight']),
                'stock_total' => max(0, (int) $p['stock_total']),
                'stock_day' => max(0, (int) $p['stock_day']),
                'min_spend' => max(self::MIN_SPEND, (int) $p['min_spend']),
                'lifetime' => max(1, (int) $p['lifetime']),
                'unit' => $p['unit'] === 'minutes' ? 'minutes' : 'hours',
                'exclude_sale' => !empty($p['exclude_sale']),
                'hero' => !empty($p['hero']),
            ];
        }
        $out['prizes'] = $prizes;

        $r = (array) ($c['rules'] ?? []) + $d['rules'];
        $out['rules'] = [
            'per_day' => max(1, (int) $r['per_day']),
            'per_campaign' => max(0, (int) $r['per_campaign']),
            'ip_cap' => max(0, (int) $r['ip_cap']),
            'retry_extra' => !empty($r['retry_extra']),
            'used_up' => $r['used_up'] === 'hide' ? 'hide' : 'today',
            'phone' => in_array($r['phone'], ['off', 'optional', 'before_spin', 'before_code'], true) ? $r['phone'] : 'before_code',
            'mobile_spin' => in_array($r['mobile_spin'] ?? '', ['both', 'swipe_only'], true) ? $r['mobile_spin'] : 'both',
        ];

        $s = (array) ($c['show'] ?? []) + $d['show'];
        $out['show'] = [
            'home' => !empty($s['home']),
            'shop' => !empty($s['shop']),
            'product' => !empty($s['product']),
            'cart' => !empty($s['cart']),
            'auto' => in_array($s['auto'], ['off', 'delay', 'exit'], true) ? $s['auto'] : 'off',
            'delay' => max(1, min(600, (int) $s['delay'])),
            'views' => max(1, min(50, (int) $s['views'])),
            'snooze_days' => max(0, min(365, (int) $s['snooze_days'])),
        ];
        return $out;
    }

    /** "2026-11-02T14:30" (datetime-local) or "" */
    private static function datetime(string $v): string
    {
        $v = trim(str_replace(' ', 'T', $v));
        return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', substr($v, 0, 16)) ? substr($v, 0, 16) : '';
    }

    public static function timestamp(string $local): ?int
    {
        if ($local === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($local, wp_timezone()))->getTimestamp();
        } catch (Exception $e) {
            return null;
        }
    }

    /** Is this campaign running at $now? Dated campaigns by their dates; undated ones only as the default. */
    public static function status(array $c, ?int $now = null): string
    {
        $now = $now ?? time();
        if (!$c['enabled']) {
            return 'off';
        }
        if (!$c['prizes'] || !array_filter($c['prizes'], static function ($p) { return $p['type'] !== 'retry'; })) {
            return 'no prizes';
        }
        $start = self::timestamp($c['starts']);
        $end = self::timestamp($c['ends']);
        if ($start === null && $end === null) {
            return $c['is_default'] ? 'default' : 'no dates';
        }
        if ($start !== null && $now < $start) {
            return 'scheduled';
        }
        if ($end !== null && $now > $end) {
            return 'ended';
        }
        return 'running';
    }

    public static function active(?int $now = null): ?array
    {
        $running = [];
        $default = null;
        foreach (self::all() as $c) {
            $st = self::status($c, $now);
            if ($st === 'running') {
                $running[] = $c;
            } elseif ($st === 'default') {
                $default = $default ?? $c;
            }
        }
        if ($running) {
            usort($running, static function ($a, $b) {
                return [$b['priority'], $b['id']] <=> [$a['priority'], $a['id']];
            });
            return $running[0];
        }
        return $default;
    }

    /** Lifetime of a prize's coupon in seconds. */
    public static function lifetime(array $p): int
    {
        return $p['lifetime'] * ($p['unit'] === 'minutes' ? MINUTE_IN_SECONDS : HOUR_IN_SECONDS);
    }

    public static function lifetime_text(array $p): string
    {
        $n = $p['lifetime'];
        if ($p['unit'] === 'hours' && $n % 24 === 0 && $n >= 24 && $n !== 48) {
            $d = (int) ($n / 24);
            return $d . ' day' . ($d === 1 ? '' : 's');
        }
        return $n . ' ' . ($p['unit'] === 'minutes' ? 'minute' : 'hour') . ($n === 1 ? '' : 's');
    }

    /** The line under the wheel, unless the campaign sets its own. */
    public static function terms(array $c): string
    {
        if ($c['look']['terms'] !== '') {
            return $c['look']['terms'];
        }
        $wins = array_values(array_filter($c['prizes'], static function ($p) { return $p['type'] !== 'retry'; }));
        if (!$wins) {
            return '';
        }
        $min = min(array_column($wins, 'min_spend'));
        $lifetimes = array_unique(array_map([self::class, 'lifetime_text'], $wins));
        $life = count($lifetimes) === 1 ? 'last ' . $lifetimes[0] : 'have a time limit';
        if ($min <= 0) {
            return 'Coupons ' . $life . ' and work once.';
        }
        return 'Coupons need a ৳' . number_format($min) . ' order, ' . $life . ' and work once.';
    }

    /** What the storefront needs to draw the wheel (no odds, stock or coupon details). */
    public static function public_view(array $c): array
    {
        $rules = $c['rules'];
        return [
            'id' => $c['id'],
            'look' => [
                'game' => $c['look']['game'],
                'button' => $c['look']['button'],
                'sheet' => $c['look']['sheet'],
                'theme' => $c['look']['theme'],
            ],
            'customTheme' => $c['look']['theme'] === 'custom' ? self::custom_theme_payload($c['customTheme']) : null,
            'title' => $c['look']['title'],
            'subtitle' => $c['look']['subtitle'],
            'terms' => self::terms($c),
            'slices' => array_map(static function ($p) {
                return ['big' => $p['big'], 'small' => $p['small'], 'hero' => $p['hero'], 'retry' => $p['type'] === 'retry'];
            }, $c['prizes']),
            'phone' => $rules['phone'],
            'perDay' => $rules['per_day'],
            'retryExtra' => $rules['retry_extra'],
            'usedUp' => $rules['used_up'],
            'mobileSpin' => $rules['mobile_spin'],
            'show' => $c['show'],
        ];
    }
}
