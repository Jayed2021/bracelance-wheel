<?php
/**
 * WooCommerce → Bracelance Wheel: Campaigns, Spin log, Settings.
 * Forms post to admin-post.php (nonce + manage_woocommerce).
 */

defined('ABSPATH') || exit;

final class Bracelance_Wheel_Admin
{
    private const PAGE = 'bracelance-wheel';
    private const CAP = 'manage_woocommerce';

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'menu'], 60);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_post_bracelance_wheel_save', [self::class, 'save_campaign']);
        add_action('admin_post_bracelance_wheel_delete', [self::class, 'delete_campaign']);
        add_action('admin_post_bracelance_wheel_settings', [self::class, 'save_settings']);
        add_action('admin_post_bracelance_wheel_cleanup', [self::class, 'run_cleanup']);
        add_action('admin_post_bracelance_wheel_refresh', [self::class, 'run_refresh']);
        add_filter('plugin_action_links_bracelance-wheel/bracelance-wheel.php', static function (array $links): array {
            array_unshift($links, '<a href="' . esc_url(self::url()) . '">Settings</a>');
            return $links;
        });
    }

    public static function menu(): void
    {
        add_submenu_page('woocommerce', 'Bracelance Wheel', 'Bracelance Wheel', self::CAP, self::PAGE, [self::class, 'render']);
    }

    /** The colour picker (custom theme fields) and media uploader (background image), this page only. */
    public static function enqueue(string $hook): void
    {
        if (strpos($hook, self::PAGE) === false) {
            return;
        }
        wp_enqueue_style('wp-color-picker');
        wp_enqueue_script('wp-color-picker');
        wp_enqueue_media();
    }

    /**
     * Admin-thumbnail swatch colours per preset — a small, UI-only echo of the
     * real theme data in src/lib/wheel-themes.ts (which also carries the
     * decoration and effect, not needed for a colour-swatch tile).
     */
    private static function theme_swatch(string $id): array
    {
        $map = [
            'default' => ['#ffffff', '#ffffff', '#e9e9e6', '#111111'],
            'ramadan' => ['linear-gradient(160deg,#0b2436,#163449)', '#163449', '#0b2436', '#cfa233'],
            'eid-fitr' => ['linear-gradient(160deg,#1f6b4a,#2c8760)', '#2c8760', '#f3ead7', '#caa44a'],
            'eid-adha' => ['linear-gradient(160deg,#1c4d36,#2a6b48)', '#2a6b48', '#f3ecd8', '#6e2a2a'],
            'durga-puja' => ['linear-gradient(160deg,#b4273a,#8f1e2e)', '#fff6ea', '#b4273a', '#c9962e'],
            'boishakh' => ['linear-gradient(160deg,#c0272d,#9e1d22)', '#fffaf2', '#c0272d', '#111111'],
            'independence-day' => ['linear-gradient(160deg,#046a38,#03502b)', '#f6fff4', '#046a38', '#da121a'],
            'victory-day' => ['linear-gradient(160deg,#03502b,#023b1e)', '#f3fbf0', '#03502b', '#b8191f'],
            'falgun' => ['linear-gradient(160deg,#f2a71b,#d9720f)', '#fff4df', '#f2a71b', '#c0392b'],
            'valentines' => ['linear-gradient(160deg,#d1366b,#b82657)', '#fff3f6', '#d1366b', '#7a1733'],
            '11-11' => ['linear-gradient(160deg,#111111,#000000)', '#111111', '#e21f26', '#ffffff'],
            '12-12' => ['linear-gradient(160deg,#d9690f,#b4540c)', '#fff7ec', '#111111', '#d9690f'],
            'black-friday' => ['linear-gradient(160deg,#0a0a0a,#000000)', '#0a0a0a', '#f4c21a', '#ffffff'],
            'cyber-monday' => ['linear-gradient(160deg,#1b1340,#120c2b)', '#120c2b', '#1b1340', '#35d0e0'],
            'summer' => ['linear-gradient(160deg,#ffd54a,#ffb300)', '#ffd54a', '#2b9fd6', '#ff6f3c'],
            'monsoon' => ['linear-gradient(160deg,#17566b,#103f4f)', '#17566b', '#eef8fa', '#2fa6c9'],
            'fall' => ['linear-gradient(160deg,#a84c1e,#7e3714)', '#a84c1e', '#fff3e6', '#d9a233'],
            'winter' => ['linear-gradient(160deg,#dfeef5,#c3e0ec)', '#ffffff', '#9fc9db', '#0f2b3a'],
            'new-year' => ['linear-gradient(160deg,#111111,#000000)', '#111111', '#caa44a', '#ffffff'],
            'mothers-day' => ['linear-gradient(160deg,#f6dbe6,#ead3ef)', '#fff6fa', '#e7b7cf', '#b3577e'],
            'fathers-day' => ['linear-gradient(160deg,#2b3a4a,#1c2531)', '#2b3a4a', '#eef1f4', '#c08a3e'],
            'campus' => ['linear-gradient(160deg,#f2c230,#e0a913)', '#fffaf0', '#1c2b4a', '#e0a913'],
            'anniversary' => ['linear-gradient(160deg,#111111,#1c1c1c)', '#111111', '#caa44a', '#ffffff'],
            'christmas' => ['linear-gradient(160deg,#14532d,#0d3b1f)', '#14532d', '#fff8f0', '#b4273a'],
        ];
        [$bg, $a, $b, $hero] = $map[$id] ?? $map['default'];
        return ['bg' => $bg, 'a' => $a, 'b' => $b, 'hero' => $hero];
    }

    private static function url(array $args = []): string
    {
        return add_query_arg(array_merge(['page' => self::PAGE], $args), admin_url('admin.php'));
    }

    private static function storefront(): string
    {
        return Bracelance_Wheel_Campaigns::shop_url();
    }

    private static function preview_link(int $campaign = 0): string
    {
        $args = ['wheel' => 'preview', 'key' => Bracelance_Wheel_Campaigns::settings()['preview_key']];
        if ($campaign > 0) {
            $args['campaign'] = $campaign;
        }
        return add_query_arg($args, self::storefront() . '/');
    }

    private static function reset_link(): string
    {
        return add_query_arg(['wheel' => 'reset', 'key' => Bracelance_Wheel_Campaigns::settings()['preview_key']], self::storefront() . '/');
    }

    private static function guard(string $nonce): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die('Not allowed.', 403);
        }
        check_admin_referer($nonce);
    }

    /* ---------------- Render ---------------- */

    public static function render(): void
    {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $tab = sanitize_key((string) ($_GET['tab'] ?? 'campaigns'));
        $settings = Bracelance_Wheel_Campaigns::settings();
        echo '<div class="wrap bracelance-wheel"><h1 class="wp-heading-inline">Bracelance Wheel</h1>';
        if ($tab === 'campaigns' && !isset($_GET['edit'])) {
            echo ' <a class="page-title-action" href="' . esc_url(self::url(['edit' => 'new'])) . '">Add campaign</a>';
        }
        echo '<hr class="wp-header-end">';
        self::notice($settings);
        echo '<nav class="nav-tab-wrapper">';
        foreach (['campaigns' => 'Campaigns', 'log' => 'Spin log', 'settings' => 'Settings'] as $k => $label) {
            printf('<a class="nav-tab%s" href="%s">%s</a>', $tab === $k ? ' nav-tab-active' : '', esc_url(self::url(['tab' => $k])), esc_html($label));
        }
        echo '</nav>';
        self::styles();
        if ($tab === 'log') {
            self::render_log();
        } elseif ($tab === 'settings') {
            self::render_settings($settings);
        } elseif (isset($_GET['edit'])) {
            self::render_edit($_GET['edit'] === 'new' ? null : Bracelance_Wheel_Campaigns::get((int) $_GET['edit']));
        } else {
            self::render_list();
        }
        echo '</div>';
    }

    private static function notice(array $settings): void
    {
        $msg = sanitize_text_field((string) ($_GET['msg'] ?? ''));
        if ($msg !== '') {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($msg) . '</p></div>';
        }
        $err = sanitize_text_field((string) ($_GET['err'] ?? ''));
        if ($err !== '') {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($err) . '</p></div>';
        }
        $active = Bracelance_Wheel_Campaigns::active();
        if (!$settings['enabled']) {
            echo '<div class="notice notice-warning"><p><strong>The wheel is off for shoppers.</strong> '
                . ($active ? 'When you switch it on (Settings), shoppers see <em>' . esc_html($active['name']) . '</em>. ' : 'No campaign would run now. ')
                . 'You can try it with the <a href="' . esc_url(self::preview_link()) . '" target="_blank" rel="noopener">preview link</a>.</p></div>';
        } else {
            echo '<div class="notice notice-info"><p><strong>The wheel is on.</strong> '
                . ($active ? 'Shoppers see <em>' . esc_html($active['name']) . '</em>.' : 'But no campaign runs right now, so shoppers see nothing.')
                . '</p></div>';
        }
    }

    private static function styles(): void
    {
        echo '<style>
.bracelance-wheel .lw-table input[type=text],.bracelance-wheel .lw-table input[type=number]{width:100%;min-width:0}
.bracelance-wheel .lw-table td{vertical-align:top;padding:6px 4px}
.bracelance-wheel .lw-table th{padding:6px 4px;font-size:12px}
.bracelance-wheel .lw-pct{display:block;color:#646970;font-size:11px;margin-top:2px}
.bracelance-wheel .lw-life{display:flex;gap:4px}.bracelance-wheel .lw-table .lw-life input[type=number]{width:60px;flex:none}.bracelance-wheel .lw-life select{min-width:0;flex:1}
.bracelance-wheel .lw-table{table-layout:fixed}.bracelance-wheel .lw-table select{width:100%;max-width:100%}
.bracelance-wheel .lw-status{display:inline-block;padding:2px 8px;border-radius:10px;background:#f0f0f1;font-size:12px}
.bracelance-wheel .lw-status.running,.bracelance-wheel .lw-status.default{background:#d7f0dd;color:#0a5c25}
.bracelance-wheel .lw-status.scheduled{background:#fcf0d0;color:#6d4b00}
.bracelance-wheel .lw-card{background:#fff;border:1px solid #dcdcde;padding:4px 16px 12px;margin:16px 0;max-width:1180px}
.bracelance-wheel .lw-card h2{font-size:15px;margin:14px 0 4px}
.bracelance-wheel .lw-warn{color:#996800}
.bracelance-wheel code.lw-link{word-break:break-all}
.bracelance-wheel .lw-theme-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:10px;max-width:980px;margin-top:4px}
.bracelance-wheel .lw-theme-tile{display:flex;flex-direction:column;gap:6px;cursor:pointer;padding:6px;border:1.5px solid #dcdcde;border-radius:10px;background:#fff}
.bracelance-wheel .lw-theme-tile.is-active,.bracelance-wheel .lw-theme-tile:has(input:checked){border-color:#111;box-shadow:0 0 0 1px #111}
.bracelance-wheel .lw-theme-tile input{position:absolute;opacity:0;width:0;height:0}
.bracelance-wheel .lw-theme-swatch{height:44px;border-radius:7px;position:relative;display:block}
.bracelance-wheel .lw-theme-swatch-custom{display:flex;align-items:center;justify-content:center;background:#f0f0f1;border:1.5px dashed #b5b5b8;font-size:20px;color:#646970}
.bracelance-wheel .lw-theme-dots{position:absolute;right:5px;bottom:5px;display:flex;gap:3px}
.bracelance-wheel .lw-theme-dots i{width:7px;height:7px;border-radius:999px;display:block;box-shadow:0 0 0 1px rgba(0,0,0,.15)}
.bracelance-wheel .lw-theme-name{font-size:11.5px;font-weight:600;line-height:1.3}
.bracelance-wheel .lw-custom-fields{display:none;margin-top:14px}
.bracelance-wheel .lw-custom-fields.is-shown{display:block}
.bracelance-wheel .lw-swatch-row{display:flex;flex-wrap:wrap;gap:16px;align-items:flex-end}
.bracelance-wheel .lw-swatch-field{display:flex;flex-direction:column;gap:3px}
.bracelance-wheel .lw-swatch-field label{font-size:11px;color:#646970}
.bracelance-wheel .lw-contrast{font-size:11px;font-weight:700;padding:1px 7px;border-radius:9px;margin-left:6px}
.bracelance-wheel .lw-contrast.pass{background:#d7f0dd;color:#0a5c25}
.bracelance-wheel .lw-contrast.warn{background:#fbe3e1;color:#8a1f12}
.bracelance-wheel .lw-guide{background:#f6f7f7;border:1px solid #dcdcde;border-radius:8px;padding:10px 14px;margin-top:14px;font-size:12.5px;line-height:1.6;max-width:720px}
.bracelance-wheel .lw-guide ul{margin:6px 0 0;padding-left:18px}
.bracelance-wheel .lw-bgpreview{width:80px;height:50px;border-radius:7px;border:1px solid #dcdcde;background-size:cover;background-position:center}
</style>';
    }

    private static function stats(): array
    {
        global $wpdb;
        $t = Bracelance_Wheel_Spins::table();
        $today = (new DateTimeImmutable('now', wp_timezone()))->format('Y-m-d');
        $out = [];
        foreach ((array) $wpdb->get_results($wpdb->prepare(
            "SELECT campaign_id, COUNT(*) AS spins, SUM(day = %s) AS today, SUM(code <> '') AS coupons, SUM(order_id > 0) AS used FROM {$t} WHERE preview = 0 GROUP BY campaign_id",
            $today
        ), ARRAY_A) as $row) {
            $out[(int) $row['campaign_id']] = $row;
        }
        return $out;
    }

    private static function render_list(): void
    {
        $all = Bracelance_Wheel_Campaigns::all();
        $stats = self::stats();
        $active = Bracelance_Wheel_Campaigns::active();
        echo '<p>One campaign shows at a time: a dated one while its dates include now (highest priority first), otherwise the default campaign.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Campaign</th><th>Status</th><th>Dates (Dhaka time)</th><th>Look</th><th>Prizes</th><th>Spins today</th><th>Spins in all</th><th>Coupons</th><th>Used in orders</th><th></th></tr></thead><tbody>';
        if (!$all) {
            echo '<tr><td colspan="10">No campaigns yet.</td></tr>';
        }
        foreach ($all as $c) {
            $st = Bracelance_Wheel_Campaigns::status($c);
            $s = $stats[$c['id']] ?? ['spins' => 0, 'today' => 0, 'coupons' => 0, 'used' => 0];
            $dates = $c['starts'] || $c['ends'] ? esc_html(str_replace('T', ' ', $c['starts'] ?: '…') . ' → ' . str_replace('T', ' ', $c['ends'] ?: '…')) : '<span class="description">No dates</span>';
            printf(
                '<tr><td><strong><a href="%s">%s</a></strong>%s%s</td><td><span class="lw-status %s">%s</span></td><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%d</td><td>%d</td><td>%d</td><td><a href="%s">Edit</a> · <a href="%s" target="_blank" rel="noopener">Preview</a></td></tr>',
                esc_url(self::url(['edit' => $c['id']])),
                esc_html($c['name']),
                $c['is_default'] ? ' <span class="description">(default)</span>' : '',
                $active && $active['id'] === $c['id'] ? ' <span class="description">· shows now</span>' : '',
                esc_attr(str_replace(' ', '-', $st)),
                esc_html(ucfirst($st)),
                $dates,
                esc_html(ucfirst($c['look']['game']) . ', ' . $c['look']['button'] . ', ' . $c['look']['sheet'] . ($c['look']['theme'] !== 'default' ? ', ' . (Bracelance_Wheel_Campaigns::PRESET_THEMES[$c['look']['theme']]['label'] ?? 'Custom') : '')),
                count($c['prizes']),
                (int) $s['today'],
                (int) $s['spins'],
                (int) $s['coupons'],
                (int) $s['used'],
                esc_url(self::url(['edit' => $c['id']])),
                esc_url(self::preview_link($c['id']))
            );
        }
        echo '</tbody></table>';
    }

    private static function select(string $name, array $options, string $value): string
    {
        $h = '<select name="' . esc_attr($name) . '">';
        foreach ($options as $k => $label) {
            $h .= '<option value="' . esc_attr((string) $k) . '"' . selected((string) $k, $value, false) . '>' . esc_html($label) . '</option>';
        }
        return $h . '</select>';
    }

    private static function check(string $name, bool $on, string $label): string
    {
        return '<label><input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked($on, true, false) . '> ' . esc_html($label) . '</label>';
    }

    private static function prize_row(int $i, array $p): string
    {
        $n = 'prizes[' . $i . ']';
        $life = '<div class="lw-life"><input type="number" min="1" name="' . $n . '[lifetime]" value="' . esc_attr((string) $p['lifetime']) . '">'
            . self::select($n . '[unit]', ['hours' => 'hours', 'minutes' => 'min'], $p['unit']) . '</div>';
        return '<tr class="lw-prize">'
            . '<td><input type="text" name="' . $n . '[big]" value="' . esc_attr($p['big']) . '" placeholder="৳100"></td>'
            . '<td><input type="text" name="' . $n . '[small]" value="' . esc_attr($p['small']) . '" placeholder="off"></td>'
            . '<td><input type="text" name="' . $n . '[title]" value="' . esc_attr($p['title']) . '" placeholder="৳100 off your order"></td>'
            . '<td>' . self::select($n . '[type]', Bracelance_Wheel_Campaigns::TYPES, $p['type']) . '</td>'
            . '<td><input type="number" step="0.01" min="0" name="' . $n . '[value]" value="' . esc_attr((string) $p['value']) . '"></td>'
            . '<td><input type="text" name="' . $n . '[template]" value="' . esc_attr($p['template']) . '" placeholder="code"></td>'
            . '<td><input type="number" min="0" class="lw-weight" name="' . $n . '[weight]" value="' . esc_attr((string) $p['weight']) . '"><span class="lw-pct"></span></td>'
            . '<td><input type="number" min="0" name="' . $n . '[stock_total]" value="' . esc_attr((string) $p['stock_total']) . '"></td>'
            . '<td><input type="number" min="0" name="' . $n . '[stock_day]" value="' . esc_attr((string) $p['stock_day']) . '"></td>'
            . '<td><input type="number" min="' . Bracelance_Wheel_Campaigns::MIN_SPEND . '" name="' . $n . '[min_spend]" value="' . esc_attr((string) $p['min_spend']) . '"></td>'
            . '<td>' . $life . '</td>'
            . '<td><input type="checkbox" name="' . $n . '[exclude_sale]" value="1"' . checked($p['exclude_sale'], true, false) . '></td>'
            . '<td><input type="checkbox" name="' . $n . '[hero]" value="1"' . checked($p['hero'], true, false) . '></td>'
            . '<td><button type="button" class="button-link lw-remove" aria-label="Remove prize">✕</button></td>'
            . '</tr>';
    }

    private static function render_edit(?array $c): void
    {
        $c = $c ?? Bracelance_Wheel_Campaigns::normalize(Bracelance_Wheel_Campaigns::defaults());
        $l = $c['look'];
        $r = $c['rules'];
        $s = $c['show'];
        if ($c['id'] > 0) {
            $active = Bracelance_Wheel_Campaigns::active();
            if (!$active || $active['id'] !== $c['id']) {
                printf(
                    '<div class="notice notice-warning" style="margin:0 0 16px"><p><strong>This campaign isn\'t the one shoppers see right now.</strong> %s is currently running, so changes here (spins per day, prizes, look) won\'t show on the storefront until this campaign takes over — check its dates and priority, or the other campaign\'s, if that\'s not what you expect.</p></div>',
                    $active ? '<a href="' . esc_url(self::url(['edit' => $active['id']])) . '"><strong>' . esc_html($active['name']) . '</strong></a> (#' . (int) $active['id'] . ')' : 'No campaign'
                );
            }
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('bracelance_wheel_save');
        echo '<input type="hidden" name="action" value="bracelance_wheel_save"><input type="hidden" name="id" value="' . (int) $c['id'] . '">';

        // Campaign
        echo '<div class="lw-card"><h2>Campaign</h2><table class="form-table"><tbody>';
        echo '<tr><th>Name</th><td><input type="text" class="regular-text" name="name" value="' . esc_attr($c['name']) . '"></td></tr>';
        echo '<tr><th>On</th><td>' . self::check('enabled', $c['enabled'], 'This campaign can run') . '<br>' . self::check('is_default', $c['is_default'], 'Default campaign: runs when no dated campaign is running (leave its dates empty)') . '</td></tr>';
        echo '<tr><th>Dates</th><td><input type="datetime-local" name="starts" value="' . esc_attr($c['starts']) . '"> → <input type="datetime-local" name="ends" value="' . esc_attr($c['ends']) . '"><p class="description">Dhaka time. It starts and stops by itself.</p></td></tr>';
        echo '<tr><th>Priority</th><td><input type="number" class="small-text" name="priority" value="' . (int) $c['priority'] . '"><p class="description">When two dated campaigns overlap, the higher number shows.</p></td></tr>';
        echo '<tr><th>Code prefix</th><td><input type="text" class="small-text" name="prefix" value="' . esc_attr($c['prefix']) . '" maxlength="8"> <span class="description">+ 6 letters, e.g. ' . esc_html($c['prefix']) . 'K7MPQ2</span></td></tr>';
        echo '</tbody></table></div>';

        // Look
        echo '<div class="lw-card"><h2>Look</h2><table class="form-table"><tbody>';
        echo '<tr><th>Game</th><td>' . self::select('look[game]', ['dial' => 'Wheel: full dial', 'arc' => 'Wheel: half (arc)'], $l['game']) . ' <span class="description">Slot machine, scratch card and gift boxes come later.</span></td></tr>';
        echo '<tr><th>Button when closed</th><td>' . self::select('look[button]', ['tab' => 'Side tab (right edge)', 'pill' => 'Floating pill (bottom left)', 'peek' => 'Peeking wheel (bottom right)'], $l['button']) . '</td></tr>';
        echo '<tr><th>Sheet</th><td>' . self::select('look[sheet]', ['light' => 'Light', 'dark' => 'Dark'], $l['sheet']) . '</td></tr>';
        echo '<tr><th>Theme</th><td><div class="lw-theme-grid" id="lw-theme-grid">';
        foreach (Bracelance_Wheel_Campaigns::PRESET_THEMES as $tid => $meta) {
            $sw = self::theme_swatch($tid);
            printf(
                '<label class="lw-theme-tile%s" data-start="%s" data-end="%s" data-heading="%s" data-sub="%s" title="%s"><input type="radio" name="look[theme]" value="%s"%s><span class="lw-theme-swatch" style="background:%s"><span class="lw-theme-dots"><i style="background:%s"></i><i style="background:%s"></i><i style="background:%s"></i></span></span><span class="lw-theme-name">%s</span></label>',
                $l['theme'] === $tid ? ' is-active' : '',
                esc_attr((string) ($meta['start'] ?? '')),
                esc_attr((string) ($meta['end'] ?? '')),
                esc_attr((string) ($meta['heading'] ?? '')),
                esc_attr((string) ($meta['sub'] ?? '')),
                esc_attr($meta['category']),
                esc_attr($tid),
                checked($l['theme'], $tid, false),
                esc_attr($sw['bg']),
                esc_attr($sw['a']),
                esc_attr($sw['b']),
                esc_attr($sw['hero']),
                esc_html($meta['label'])
            );
        }
        printf(
            '<label class="lw-theme-tile lw-theme-custom-tile%s" title="Your own background and colours"><input type="radio" name="look[theme]" value="custom"%s><span class="lw-theme-swatch lw-theme-swatch-custom">+</span><span class="lw-theme-name">Custom</span></label>',
            $l['theme'] === 'custom' ? ' is-active' : '',
            checked($l['theme'], 'custom', false)
        );
        echo '</div><p class="description">Picking a dated preset (Pohela Boishakh, Independence Day, Valentine\'s, …) fills Start/End above if they\'re empty — it never overwrites dates you\'ve already set. Colours, decoration and effect for every preset are code, nothing to upload. Religious presets (Ramadan, the two Eids, Durga Puja) have no fixed Gregorian date — set Start/End yourself each year.</p></td></tr>';

        $ct = $c['customTheme'];
        echo '<tr class="lw-custom-row"><th>Custom theme</th><td>';
        echo '<div class="lw-custom-fields' . ($l['theme'] === 'custom' ? ' is-shown' : '') . '" id="lw-custom-fields">';
        echo '<div class="lw-guide"><strong>Custom theme guide</strong><ul>'
            . '<li>Background image: phone <strong>1080 × 1600</strong>, desktop <strong>1920 × 1080</strong>. WebP, under 200 KB.</li>'
            . '<li>Keep the <strong>middle 70%</strong> calm — the wheel sits there and covers it.</li>'
            . '<li>Slice label colour needs <strong>4.5:1 contrast</strong> against its slice colour — checked live below.</li>'
            . '<li>No image needed: a plain colour or a two-colour gradient works too.</li>'
            . '</ul></div>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th>Background</th><td>'
            . self::select('customTheme[bg_type]', ['gradient' => 'Gradient', 'color' => 'Solid colour', 'image' => 'Uploaded image'], $ct['bg_type'])
            . ' <span class="lw-swatch-row" style="margin-top:8px">'
            . '<span class="lw-swatch-field"><label>Colour 1</label><input type="text" class="lw-color" name="customTheme[bg_color]" value="' . esc_attr($ct['bg_color']) . '"></span>'
            . '<span class="lw-swatch-field lw-bg-color2-field"><label>Colour 2 (gradient)</label><input type="text" class="lw-color" name="customTheme[bg_color2]" value="' . esc_attr($ct['bg_color2']) . '"></span>'
            . '<span class="lw-swatch-field lw-bg-image-field"><label>Image</label><button type="button" class="button" id="lw-bg-upload">Choose from media library</button><input type="hidden" name="customTheme[bg_image_id]" id="lw-bg-image-id" data-url="' . esc_url((string) ($ct['bg_image_id'] ? wp_get_attachment_image_url((int) $ct['bg_image_id'], 'large') : '')) . '" value="' . (int) $ct['bg_image_id'] . '"></span>'
            . '<span class="lw-swatch-field"><label>Preview</label><span class="lw-bgpreview" id="lw-bgpreview"></span></span>'
            . '</span></td></tr>';
        echo '<tr><th>Text on the sheet</th><td class="lw-swatch-row">'
            . '<span class="lw-swatch-field"><label>Heading / body text</label><input type="text" class="lw-color" name="customTheme[sheet_text]" value="' . esc_attr($ct['sheet_text']) . '"></span>'
            . '<span class="lw-swatch-field"><label>Muted text</label><input type="text" class="lw-color" name="customTheme[sheet_muted]" value="' . esc_attr($ct['sheet_muted']) . '"></span>'
            . '</td></tr>';
        echo '<tr><th>Slice colours</th><td class="lw-swatch-row">'
            . '<span class="lw-swatch-field"><label>Slice A</label><input type="text" class="lw-color" name="customTheme[slice_a]" value="' . esc_attr($ct['slice_a']) . '"></span>'
            . '<span class="lw-swatch-field"><label>Slice B</label><input type="text" class="lw-color" name="customTheme[slice_b]" value="' . esc_attr($ct['slice_b']) . '"></span>'
            . '<span class="lw-swatch-field"><label>Stand-out slice</label><input type="text" class="lw-color" name="customTheme[hero]" value="' . esc_attr($ct['hero']) . '"></span>'
            . '<span class="lw-swatch-field"><label>Label on A/B <span class="lw-contrast" id="lw-contrast-slice"></span></label><input type="text" class="lw-color" name="customTheme[slice_text]" value="' . esc_attr($ct['slice_text']) . '"></span>'
            . '<span class="lw-swatch-field"><label>Label on stand-out <span class="lw-contrast" id="lw-contrast-hero"></span></label><input type="text" class="lw-color" name="customTheme[hero_text]" value="' . esc_attr($ct['hero_text']) . '"></span>'
            . '</td></tr>';
        echo '<tr><th>Pointer / hub</th><td class="lw-swatch-row">'
            . '<span class="lw-swatch-field"><label>Colour</label><input type="text" class="lw-color" name="customTheme[ring]" value="' . esc_attr($ct['ring']) . '"></span>'
            . '<span class="lw-swatch-field"><label>Hub text <span class="lw-contrast" id="lw-contrast-hub"></span></label><input type="text" class="lw-color" name="customTheme[hub_text]" value="' . esc_attr($ct['hub_text']) . '"></span>'
            . '</td></tr>';
        echo '<tr><th>Light effect</th><td>' . self::select('customTheme[effect]', array_combine(Bracelance_Wheel_Campaigns::EFFECTS, ['None', 'Snow', 'Lanterns', 'Confetti', 'Petals', 'Leaves', 'Rain', 'Sparkles']), $ct['effect']) . '</td></tr>';
        echo '<tr><th>Heading override</th><td><input type="text" class="regular-text" name="customTheme[heading]" value="' . esc_attr($ct['heading']) . '" placeholder="' . esc_attr($l['title']) . '"></td></tr>';
        echo '<tr><th>Sub-heading override</th><td><input type="text" class="large-text" name="customTheme[sub]" value="' . esc_attr($ct['sub']) . '" placeholder="' . esc_attr($l['subtitle']) . '"></td></tr>';
        echo '</tbody></table></div></td></tr>';
        echo '<tr><th>Presets</th><td><button type="button" class="button lw-preset" data-g="dial" data-b="tab" data-s="light">A · Dial</button> <button type="button" class="button lw-preset" data-g="dial" data-b="pill" data-s="dark">B · Night</button> <button type="button" class="button lw-preset" data-g="arc" data-b="peek" data-s="light">C · Arc</button> <span class="description">Sets the three choices above.</span></td></tr>';
        echo '<tr><th>Heading</th><td><input type="text" class="regular-text" name="look[title]" value="' . esc_attr($l['title']) . '"></td></tr>';
        echo '<tr><th>Sub-heading</th><td><input type="text" class="large-text" name="look[subtitle]" value="' . esc_attr($l['subtitle']) . '"></td></tr>';
        echo '<tr><th>Terms line</th><td><input type="text" class="large-text" name="look[terms]" value="' . esc_attr($l['terms']) . '" placeholder="' . esc_attr(Bracelance_Wheel_Campaigns::terms(['look' => ['terms' => ''], 'prizes' => $c['prizes']] + $c)) . '"><p class="description">Empty: written from the prizes (shown as the placeholder).</p></td></tr>';
        echo '</tbody></table></div>';

        // Prizes
        echo '<div class="lw-card"><h2>Prizes (slices, clockwise from the top)</h2>';
        echo '<p class="description">Odds are weights: a slice wins weight ÷ total of all weights. Stock 0 = unlimited; a slice that runs out keeps showing but can\'t win. Minimum spend: the bag total a coupon needs (0 = none). Lifetime starts at the win. Every coupon works once and can\'t be combined with another coupon.</p>';
        echo '<p class="description lw-warn">A "৳ off" prize with "Exclude sale items" is refused by WooCommerce for any bag that contains a sale item (a flat amount can\'t be split between items). Use % off for those.</p>';
        echo '<table class="widefat lw-table"><thead><tr><th style="width:6%">Big text</th><th style="width:8%">Small text</th><th style="width:13%">Prize name</th><th style="width:12%">Type</th><th style="width:6%">Value</th><th style="width:9%">Template coupon</th><th style="width:6%">Odds</th><th style="width:5%">Stock</th><th style="width:5%">Per day</th><th style="width:7%">Min ৳</th><th style="width:13%">Lifetime</th><th style="width:4%">Excl. sale</th><th style="width:4%">Stand out</th><th style="width:2%"></th></tr></thead><tbody id="lw-prizes">';
        foreach ($c['prizes'] as $i => $p) {
            echo self::prize_row($i, $p);
        }
        echo '</tbody></table>';
        echo '<template id="lw-prize-template">' . self::prize_row(999, Bracelance_Wheel_Campaigns::prize_defaults()) . '</template>';
        echo '<p><button type="button" class="button" id="lw-add">Add prize</button> <span class="description">Up to ' . Bracelance_Wheel_Campaigns::MAX_PRIZES . '. Value: taka for ৳ off, percent for % off; ignored for free delivery, template and try again.</span></p>';
        foreach ($c['prizes'] as $p) {
            if ($p['type'] === 'template' && ($p['template'] === '' || !wc_get_coupon_id_by_code($p['template']))) {
                echo '<p class="lw-warn">Template coupon "' . esc_html($p['template']) . '" for "' . esc_html($p['title']) . '" doesn\'t exist; that prize would give a plain coupon worth nothing.</p>';
            }
        }
        echo '</div>';

        // Rules
        echo '<div class="lw-card"><h2>Rules</h2><table class="form-table"><tbody>';
        echo '<tr><th>Spins per visitor</th><td><input type="number" min="1" class="small-text" name="rules[per_day]" value="' . (int) $r['per_day'] . '"> per day, <input type="number" min="0" class="small-text" name="rules[per_campaign]" value="' . (int) $r['per_campaign'] . '"> in the whole campaign (0 = no limit)<p class="description">Counted on the server by device, phone and account. A day is Dhaka time.</p></td></tr>';
        echo '<tr><th>Soft IP cap</th><td><input type="number" min="0" class="small-text" name="rules[ip_cap]" value="' . (int) $r['ip_cap'] . '"> spins per day from one internet address (0 = none). Mobile networks share addresses, so keep it generous.</td></tr>';
        echo '<tr><th>Try again</th><td>' . self::check('rules[retry_extra]', $r['retry_extra'], 'Landing on "Try again" gives one free spin (once a day)') . '</td></tr>';
        echo '<tr><th>When spins are used up</th><td>' . self::select('rules[used_up]', ['today' => 'Show "No spins left today" with the coupons won', 'hide' => 'Hide the button'], $r['used_up']) . '</td></tr>';
        echo '<tr><th>Phone number</th><td>' . self::select('rules[phone]', ['off' => 'Off', 'optional' => 'Optional (after the win)', 'before_spin' => 'Required before the spin', 'before_code' => 'Required before the code'], $r['phone']) . '<p class="description">Signed-in shoppers skip it (their account is used). A coupon with a number works only when the order\'s billing phone (or the account) matches.</p></td></tr>';
        echo '<tr><th>Mobile spin control</th><td>' . self::select('rules[mobile_spin]', ['both' => 'Tap or swipe', 'swipe_only' => 'Swipe only'], $r['mobile_spin']) . '<p class="description">Desktop always keeps a tap-to-spin button. Swipe only removes it on phones and tablets, so spinning takes a real flick of the wheel.</p></td></tr>';
        echo '</tbody></table></div>';

        // Show
        echo '<div class="lw-card"><h2>Where and when it shows</h2><table class="form-table"><tbody>';
        echo '<tr><th>Pages</th><td>' . self::check('show[home]', $s['home'], 'Homepage') . '<br>' . self::check('show[shop]', $s['shop'], 'Shop and category pages') . '<br>' . self::check('show[product]', $s['product'], 'Product pages') . '<br>' . self::check('show[cart]', $s['cart'], 'Bag page') . '<p class="description">Never on checkout.</p></td></tr>';
        echo '<tr><th>Opens</th><td>' . self::select('show[auto]', ['off' => 'Only when tapped', 'delay' => 'By itself after a few seconds', 'exit' => 'By itself on exit intent'], $s['auto']) . ' after <input type="number" min="1" class="small-text" name="show[delay]" value="' . (int) $s['delay'] . '"> seconds<p class="description">Exit intent: on desktop when the mouse leaves the window; on phones a quick scroll back up. It opens by itself only once per campaign on each phone or computer; after that the shopper opens it from the button.</p></td></tr>';
        echo '<tr><th>Page views first</th><td><input type="number" min="1" class="small-text" name="show[views]" value="' . (int) $s['views'] . '"> page views before the button shows (1 = right away)</td></tr>';
        echo '<tr><th>Show again</th><td><input type="number" min="0" class="small-text" name="show[snooze_days]" value="' . (int) $s['snooze_days'] . '"> days after the shopper closes it without spinning (no opening by itself) or hides the button</td></tr>';
        echo '</tbody></table></div>';

        submit_button($c['id'] ? 'Save campaign' : 'Add campaign');
        echo '</form>';
        if ($c['id']) {
            echo '<p><a href="' . esc_url(self::preview_link($c['id'])) . '" target="_blank" rel="noopener">Preview this campaign on the shop</a></p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'Delete this campaign? Its spins stay in the log and its coupons keep working.\')">';
            wp_nonce_field('bracelance_wheel_delete');
            echo '<input type="hidden" name="action" value="bracelance_wheel_delete"><input type="hidden" name="id" value="' . (int) $c['id'] . '">';
            submit_button('Delete campaign', 'delete small', 'submit', false);
            echo '</form>';
        }
        ?>
<script>
(function () {
  var body = document.getElementById('lw-prizes'), tpl = document.getElementById('lw-prize-template'), max = <?php echo (int) Bracelance_Wheel_Campaigns::MAX_PRIZES; ?>;
  function renumber() {
    body.querySelectorAll('tr.lw-prize').forEach(function (tr, i) {
      tr.querySelectorAll('[name^="prizes["]').forEach(function (el) { el.name = el.name.replace(/^prizes\[\d+\]/, 'prizes[' + i + ']'); });
    });
    odds();
  }
  function odds() {
    var w = Array.prototype.map.call(body.querySelectorAll('.lw-weight'), function (el) { return Math.max(0, +el.value || 0); });
    var t = w.reduce(function (a, b) { return a + b; }, 0);
    body.querySelectorAll('.lw-pct').forEach(function (el, i) { el.textContent = t ? (Math.round(w[i] / t * 1000) / 10) + '%' : '–'; });
    document.getElementById('lw-add').disabled = body.querySelectorAll('tr.lw-prize').length >= max;
  }
  document.getElementById('lw-add').addEventListener('click', function () {
    if (body.querySelectorAll('tr.lw-prize').length >= max) return;
    body.appendChild(tpl.content.cloneNode(true)); renumber();
  });
  body.addEventListener('click', function (e) { if (e.target.closest('.lw-remove')) { e.target.closest('tr').remove(); renumber(); } });
  body.addEventListener('input', function (e) { if (e.target.classList.contains('lw-weight')) odds(); });
  document.querySelectorAll('.lw-preset').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelector('[name="look[game]"]').value = b.dataset.g;
      document.querySelector('[name="look[button]"]').value = b.dataset.b;
      document.querySelector('[name="look[sheet]"]').value = b.dataset.s;
    });
  });
  odds();
})();
</script>
<script>
(function () {
  // ---- theme tiles: active highlight + date/heading autofill (never overwrites a value already set) ----
  var grid = document.getElementById('lw-theme-grid');
  var startEl = document.querySelector('[name="starts"]'), endEl = document.querySelector('[name="ends"]');
  var titleEl = document.querySelector('[name="look[title]"]'), subtitleEl = document.querySelector('[name="look[subtitle]"]');
  var customFields = document.getElementById('lw-custom-fields');
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function fillDate(md, time) {
    if (!md) return '';
    var y = new Date().getFullYear(), parts = md.split('-');
    return y + '-' + parts[0] + '-' + parts[1] + 'T' + time;
  }
  grid.addEventListener('change', function (e) {
    var input = e.target.closest('input[name="look[theme]"]');
    if (!input) return;
    grid.querySelectorAll('.lw-theme-tile').forEach(function (t) { t.classList.toggle('is-active', t.contains(input)); });
    customFields.classList.toggle('is-shown', input.value === 'custom');
    var tile = input.closest('.lw-theme-tile');
    if (tile && tile.dataset.start && !startEl.value) startEl.value = fillDate(tile.dataset.start, '00:00');
    if (tile && tile.dataset.end && !endEl.value) endEl.value = fillDate(tile.dataset.end, '23:59');
    // Same rule as the dates: only fill a heading/sub-heading that's still empty, never overwrite what's typed.
    if (tile && tile.dataset.heading && !titleEl.value) titleEl.value = tile.dataset.heading;
    if (tile && tile.dataset.sub && !subtitleEl.value) subtitleEl.value = tile.dataset.sub;
  });

  // ---- custom theme: background type toggles which fields show ----
  var bgType = document.querySelector('[name="customTheme[bg_type]"]');
  var color2Field = document.querySelector('.lw-bg-color2-field'), imageField = document.querySelector('.lw-bg-image-field');
  var preview = document.getElementById('lw-bgpreview');
  function syncBgFields() {
    var v = bgType.value;
    color2Field.style.display = v === 'gradient' ? '' : 'none';
    imageField.style.display = v === 'image' ? '' : 'none';
    var c1 = document.querySelector('[name="customTheme[bg_color]"]').value || '#111111';
    var c2 = document.querySelector('[name="customTheme[bg_color2]"]').value || '#1c1c1c';
    if (v === 'gradient') { preview.style.background = 'linear-gradient(160deg,' + c1 + ',' + c2 + ')'; preview.style.backgroundImage = ''; }
    else if (v === 'color') { preview.style.background = c1; }
    else {
      var url = document.getElementById('lw-bg-image-id').dataset.url;
      preview.style.background = url ? 'url(' + url + ') center/cover' : '#ddd';
    }
  }
  bgType.addEventListener('change', syncBgFields);
  document.querySelectorAll('[name="customTheme[bg_color]"],[name="customTheme[bg_color2]"]').forEach(function (el) { el.addEventListener('input', syncBgFields); });
  syncBgFields();

  // ---- media library upload for the custom background image ----
  var uploadBtn = document.getElementById('lw-bg-upload');
  if (uploadBtn && window.wp && window.wp.media) {
    uploadBtn.addEventListener('click', function (e) {
      e.preventDefault();
      var frame = window.wp.media({ title: 'Choose a wheel background', library: { type: 'image' }, button: { text: 'Use this image' }, multiple: false });
      frame.on('select', function () {
        var att = frame.state().get('selection').first().toJSON();
        document.getElementById('lw-bg-image-id').value = att.id;
        document.getElementById('lw-bg-image-id').dataset.url = att.url;
        syncBgFields();
      });
      frame.open();
    });
  }

  // ---- live 4.5:1 contrast check (same formula as the design artifact) ----
  function luminance(hex) {
    hex = (hex || '').replace('#', '');
    if (hex.length !== 6) return null;
    var r = parseInt(hex.substr(0, 2), 16) / 255, g = parseInt(hex.substr(2, 2), 16) / 255, b = parseInt(hex.substr(4, 2), 16) / 255;
    function f(v) { return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
  }
  function contrast(h1, h2) {
    var l1 = luminance(h1), l2 = luminance(h2);
    if (l1 === null || l2 === null) return null;
    l1 += 0.05; l2 += 0.05;
    return Math.max(l1, l2) / Math.min(l1, l2);
  }
  function badge(id, ratio) {
    var el = document.getElementById(id);
    if (!el) return;
    if (ratio === null) { el.textContent = ''; el.className = 'lw-contrast'; return; }
    el.textContent = ratio.toFixed(1) + ':1';
    el.className = 'lw-contrast ' + (ratio >= 4.5 ? 'pass' : 'warn');
  }
  function checkContrast() {
    var v = function (n) { var el = document.querySelector('[name="customTheme[' + n + ']"]'); return el ? el.value : ''; };
    badge('lw-contrast-slice', Math.min(contrast(v('slice_text'), v('slice_a')) || 99, contrast(v('slice_text'), v('slice_b')) || 99));
    badge('lw-contrast-hero', contrast(v('hero_text'), v('hero')));
    badge('lw-contrast-hub', contrast(v('hub_text'), v('ring')));
  }
  document.querySelectorAll('#lw-custom-fields input.lw-color').forEach(function (el) { el.addEventListener('input', checkContrast); });
  checkContrast();

  // ---- WordPress colour pickers on every custom-theme colour field ----
  if (window.jQuery && window.jQuery.fn.wpColorPicker) {
    window.jQuery('.lw-color').wpColorPicker({ change: function () { setTimeout(function () { syncBgFields(); checkContrast(); }, 30); } });
  }
})();
</script>
        <?php
    }

    private static function render_log(): void
    {
        global $wpdb;
        $t = Bracelance_Wheel_Spins::table();
        $campaign = (int) ($_GET['campaign'] ?? 0);
        $where = $campaign > 0 ? $wpdb->prepare('WHERE campaign_id = %d', $campaign) : '';
        $rows = (array) $wpdb->get_results("SELECT * FROM {$t} {$where} ORDER BY id DESC LIMIT 200", ARRAY_A);
        $names = array_map(static function ($c) { return $c['name']; }, Bracelance_Wheel_Campaigns::all());
        echo '<form method="get" style="margin:12px 0"><input type="hidden" name="page" value="' . self::PAGE . '"><input type="hidden" name="tab" value="log">';
        echo self::select('campaign', [0 => 'All campaigns'] + $names, (string) $campaign) . ' <button class="button">Filter</button> <span class="description">Latest 200 spins. Reports come in a later update.</span></form>';
        echo '<table class="widefat striped"><thead><tr><th>#</th><th>When (Dhaka)</th><th>Campaign</th><th>Prize</th><th>Code</th><th>Expires</th><th>Phone</th><th>Account</th><th>Order</th><th></th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="10">No spins yet.</td></tr>';
        }
        foreach ($rows as $row) {
            $when = get_date_from_gmt($row['created_gmt'], 'j M Y, H:i');
            $exp = $row['expires_gmt'] ? get_date_from_gmt($row['expires_gmt'], 'j M, H:i') : '';
            printf(
                '<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                (int) $row['id'],
                esc_html($when),
                esc_html($names[(int) $row['campaign_id']] ?? '#' . $row['campaign_id']),
                esc_html($row['prize']),
                $row['coupon_id'] ? '<a href="' . esc_url(get_edit_post_link((int) $row['coupon_id']) ?: '#') . '"><code>' . esc_html($row['code']) . '</code></a>' : ($row['type'] === 'retry' ? '–' : '<span class="description">not claimed</span>'),
                esc_html($exp),
                esc_html(Bracelance_Wheel_Coupons::mask_phone($row['phone'])),
                (int) $row['user_id'] > 0 ? '<a href="' . esc_url(get_edit_user_link((int) $row['user_id'])) . '">#' . (int) $row['user_id'] . '</a>' : 'Guest',
                (int) $row['order_id'] > 0 ? '<a href="' . esc_url(admin_url('post.php?post=' . (int) $row['order_id'] . '&action=edit')) . '">#' . (int) $row['order_id'] . '</a>' : '',
                (int) $row['preview'] === 2 ? '<span class="description">reset (test)</span>' : ($row['preview'] ? '<span class="description">preview</span>' : '')
            );
        }
        echo '</tbody></table>';
    }

    private static function render_settings(array $s): void
    {
        $last = get_option('bracelance_wheel_last_cleanup', []);
        $update = get_option('bracelance_wheel_last_update', []);
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('bracelance_wheel_settings');
        echo '<input type="hidden" name="action" value="bracelance_wheel_settings">';
        echo '<div class="lw-card"><table class="form-table"><tbody>';
        echo '<tr><th>Wheel for shoppers</th><td>' . self::check('enabled', $s['enabled'], 'On: shoppers see the running campaign') . '<p class="description">Off: nobody sees a wheel except through the preview link.</p></td></tr>';
        echo '<tr><th>Preview link</th><td><code class="lw-link">' . esc_html(self::preview_link()) . '</code><p class="description">Shows the wheel on the shop even while it is off, including campaigns that aren\'t running (add <code>&amp;campaign=ID</code>; the Campaigns list has a link for each). Preview spins make real coupons (marked "preview"), don\'t count as shoppers\' spins, and stop at 30 per campaign per day. Signed in as a shop manager, <code>?wheel=preview</code> alone also works. Keep the link to yourself.</p>'
            . self::check('new_key', false, 'Make a new preview link (the old one stops working)') . '</td></tr>';
        echo '<tr><th>Clean-up</th><td>Delete wheel coupons that expired unused <input type="number" min="1" class="small-text" name="cleanup_days" value="' . (int) $s['cleanup_days'] . '"> days ago. Daily at 04:00. Used coupons and other coupons are never touched.'
            . (!empty($last['time']) ? '<p class="description">Last run: ' . esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', strtotime($last['time'])), 'j M Y, H:i')) . ', deleted ' . (int) $last['deleted'] . '.</p>' : '') . '</td></tr>';
        echo '<tr><th>Most coupons held at once</th><td><input type="number" min="0" class="small-text" name="coupon_cap" value="' . (int) $s['coupon_cap'] . '"><p class="description">Most coupons a shopper can hold unused at once. A new win beyond this retires the oldest to make room, so spinning again always feels worth it instead of just piling coupons up. 0 = no cap.</p></td></tr>';
        echo '<tr><th>Update source</th><td><input type="url" class="regular-text" name="update_source" placeholder="Off: update by uploading the zip" value="' . esc_attr($s['update_source']) . '"><p class="description">Where the plugin checks for new versions every hour: an https address serving the repo\'s public/ folder (it reads /bracelance-wheel/version.json there). Empty = no self-updates.</p></td></tr>';
        echo '<tr><th>Headless storefront</th><td><input type="url" class="regular-text" name="storefront_url" placeholder="Not used yet" value="' . esc_attr($s['storefront_url']) . '"> '
            . '<input type="text" class="regular-text" name="secret" placeholder="Shared secret" autocomplete="off" value="' . esc_attr($s['secret']) . '">'
            . '<p class="description">Leave both empty while the wheel runs on this WordPress site. Only for a future Next.js storefront: its address (preview and reset links open there, and saving tells it to refresh) and the secret it sends as X-Wheel-Secret.</p></td></tr>';
        echo '<tr><th>Plugin</th><td>Version ' . esc_html(BRACELANCE_WHEEL_VERSION) . '. ' . ($s['update_source'] !== '' ? 'Updates itself every hour.' : 'Self-updates off (no update source).')
            . (!empty($update['time']) ? '<p class="description">Last update: ' . esc_html($update['time']) . ' → ' . esc_html((string) ($update['installed'] ?? '')) . (!empty($update['error']) ? ' (' . esc_html($update['error']) . ')' : '') . '</p>' : '') . '</td></tr>';
        echo '</tbody></table></div>';
        submit_button('Save settings');
        echo '</form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('bracelance_wheel_cleanup');
        echo '<input type="hidden" name="action" value="bracelance_wheel_cleanup">';
        submit_button('Run clean-up now', 'secondary', 'submit', false);
        echo '</form>';
        self::render_testing();
    }

    /** Settings → Testing: refresh the storefront now, and reset a test shopper. */
    private static function render_testing(): void
    {
        $last = Bracelance_Wheel_Refresh::last();
        $ok = ($last['status'] ?? 0) === 200;
        echo '<h2 style="margin-top:28px">Testing</h2><div class="lw-card"><table class="form-table"><tbody>';
        if (Bracelance_Wheel_Refresh::base() !== '') {
        echo '<tr><th>Storefront refresh</th><td><p>Saving a campaign or these settings tells the storefront (<code>' . esc_html(Bracelance_Wheel_Refresh::base() ?: 'not set') . '</code>) to show the change on the next visit. Without that, it shows within a minute.</p>';
        if (!empty($last['time'])) {
            echo '<p class="description">Last refresh: ' . esc_html(get_date_from_gmt(gmdate('Y-m-d H:i:s', strtotime($last['time'])), 'j M Y, H:i:s'))
                . ' — ' . ($ok ? '<strong style="color:#00a32a">worked</strong>' : '<strong style="color:#d63638">failed</strong>: ' . esc_html(Bracelance_Wheel_Refresh::describe($last))) . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:8px">';
        wp_nonce_field('bracelance_wheel_refresh');
        echo '<input type="hidden" name="action" value="bracelance_wheel_refresh">';
        submit_button('Refresh the storefront now', 'secondary', 'submit', false);
        echo '</form></td></tr>';
        }
        echo '<tr><th>Reset a test shopper</th><td><code class="lw-link">' . esc_html(self::reset_link()) . '</code>'
            . '<p><a class="button" href="' . esc_url(self::reset_link()) . '" target="_blank" rel="noopener">Open the reset link</a> '
            . '<button type="button" class="button" id="lw-copy-reset">Copy link</button></p>'
            . '<p class="description">Open it in the browser or phone you test with. It gives that browser its spins back as if it had never spun: '
            . 'its spins stop counting (kept in the Spin log as "reset (test)"), its unused wheel coupons are deleted, and the wheel’s saved state on that device '
            . '(coupons, opened-once, page views, hidden button) is cleared. Signed in, it resets that account too. Coupons already used in orders stay. '
            . 'Then it opens the shop as a normal shopper (not preview). Uses the preview key: make a new preview link above and this one stops working too. Keep it to yourself.</p></td></tr>';
        echo '</tbody></table></div>';
        echo "<script>(function(){var b=document.getElementById('lw-copy-reset');if(!b)return;b.addEventListener('click',function(){var t=b.closest('td').querySelector('code').textContent;(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){b.textContent='Copied';},function(){b.textContent='Select the link above';});});})();</script>";
    }

    /* ---------------- Save ---------------- */

    public static function save_campaign(): void
    {
        self::guard('bracelance_wheel_save');
        $in = wp_unslash($_POST);
        $prizes = [];
        foreach ((array) ($in['prizes'] ?? []) as $p) {
            if (is_array($p)) {
                $prizes[] = $p + ['exclude_sale' => false, 'hero' => false];
            }
        }
        $c = [
            'id' => (int) ($in['id'] ?? 0),
            'name' => $in['name'] ?? '',
            'enabled' => !empty($in['enabled']),
            'is_default' => !empty($in['is_default']),
            'starts' => $in['starts'] ?? '',
            'ends' => $in['ends'] ?? '',
            'priority' => $in['priority'] ?? 10,
            'prefix' => $in['prefix'] ?? 'LW-',
            'look' => (array) ($in['look'] ?? []),
            'customTheme' => (array) ($in['customTheme'] ?? []),
            'prizes' => $prizes,
            'rules' => ((array) ($in['rules'] ?? [])) + ['retry_extra' => false],
            'show' => ((array) ($in['show'] ?? [])) + ['home' => false, 'shop' => false, 'product' => false, 'cart' => false],
        ];
        $c['rules']['retry_extra'] = !empty($in['rules']['retry_extra']);
        foreach (['home', 'shop', 'product', 'cart'] as $k) {
            $c['show'][$k] = !empty($in['show'][$k]);
        }
        $id = Bracelance_Wheel_Campaigns::save($c);
        Bracelance_Wheel_Refresh::queue();
        wp_safe_redirect(self::url(['edit' => $id, 'msg' => 'Campaign saved.']));
        exit;
    }

    public static function delete_campaign(): void
    {
        self::guard('bracelance_wheel_delete');
        Bracelance_Wheel_Campaigns::delete((int) ($_POST['id'] ?? 0));
        Bracelance_Wheel_Refresh::queue();
        wp_safe_redirect(self::url(['msg' => 'Campaign deleted.']));
        exit;
    }

    public static function save_settings(): void
    {
        self::guard('bracelance_wheel_settings');
        $s = [
            'enabled' => !empty($_POST['enabled']),
            'cleanup_days' => max(1, (int) ($_POST['cleanup_days'] ?? 7)),
            'coupon_cap' => max(0, (int) ($_POST['coupon_cap'] ?? 3)),
            'update_source' => untrailingslashit(esc_url_raw(trim(wp_unslash((string) ($_POST['update_source'] ?? ''))), ['https'])),
            'storefront_url' => untrailingslashit(esc_url_raw(trim(wp_unslash((string) ($_POST['storefront_url'] ?? ''))), ['https'])),
            'secret' => sanitize_text_field(wp_unslash((string) ($_POST['secret'] ?? ''))),
        ];
        if (!empty($_POST['new_key'])) {
            $s['preview_key'] = wp_generate_password(16, false, false);
        }
        Bracelance_Wheel_Campaigns::save_settings($s);
        Bracelance_Wheel_Refresh::queue();
        wp_safe_redirect(self::url(['tab' => 'settings', 'msg' => 'Settings saved.']));
        exit;
    }

    public static function run_refresh(): void
    {
        self::guard('bracelance_wheel_refresh');
        $r = Bracelance_Wheel_Refresh::send();
        wp_safe_redirect(self::url(['tab' => 'settings', ($r['status'] === 200 ? 'msg' : 'err') => Bracelance_Wheel_Refresh::describe($r)]));
        exit;
    }

    public static function run_cleanup(): void
    {
        self::guard('bracelance_wheel_cleanup');
        $n = Bracelance_Wheel_Coupons::cleanup();
        wp_safe_redirect(self::url(['tab' => 'settings', 'msg' => sprintf('Clean-up done: %d expired unused wheel coupons deleted.', $n)]));
        exit;
    }
}

add_action('plugins_loaded', ['Bracelance_Wheel_Admin', 'boot'], 20);
