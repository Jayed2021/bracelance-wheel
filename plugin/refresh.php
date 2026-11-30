<?php
/**
 * Only for a future headless storefront (Settings → Headless storefront). While the
 * wheel runs inside WordPress (no storefront set) this does nothing: the popup asks
 * WordPress for the campaign on every page load.
 *
 * Tells the storefront that wheel settings changed, so shoppers see them at once.
 *
 * The storefront keeps the running campaign (GET /api/wheel/) in its data cache
 * under the tag "wheel". Saving a campaign, deleting one, saving Settings or
 * installing an update POSTs { now: ["wheel"] } to <storefront>/api/revalidate/
 * with the shared secret (Settings → Headless storefront: Shared secret), after the admin page has been answered.
 * Settings → Testing also has a "Refresh the storefront now" button that waits
 * for the answer and shows it. The last result is kept in bracelance_wheel_last_refresh.
 */

defined('ABSPATH') || exit;

final class Bracelance_Wheel_Refresh
{
    private const LAST = 'bracelance_wheel_last_refresh';
    private static bool $queued = false;

    public static function boot(): void
    {
        add_action('shutdown', [self::class, 'flush'], 1000);
    }

    /** The storefront address, or '' when none is set (no refresh possible). */
    public static function base(): string
    {
        return Bracelance_Wheel_Campaigns::settings()['storefront_url'];
    }

    /** Refresh at the end of this request (after the redirect has been sent). */
    public static function queue(): void
    {
        self::$queued = true;
    }

    public static function flush(): void
    {
        if (!self::$queued || self::base() === '') {
            return;
        }
        self::$queued = false;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        self::send();
    }

    /** @return array{time:string, url:string, status:int, error:string} */
    public static function send(): array
    {
        $base = self::base();
        $secret = Bracelance_Wheel_Campaigns::settings()['secret'];
        $out = ['time' => gmdate('c'), 'url' => $base, 'status' => 0, 'error' => ''];
        if ($base === '') {
            $out['error'] = 'No storefront address (Settings → Headless storefront).';
        } elseif ($secret === '') {
            $out['error'] = 'No shared secret (Settings → Headless storefront).';
        } else {
            $response = wp_remote_post($base . '/api/revalidate/', [
                'timeout' => 8,
                'headers' => ['Authorization' => 'Bearer ' . $secret, 'Content-Type' => 'application/json'],
                'body' => wp_json_encode(['now' => ['wheel']]),
            ]);
            if (is_wp_error($response)) {
                $out['error'] = $response->get_error_message();
            } else {
                $out['status'] = (int) wp_remote_retrieve_response_code($response);
                if ($out['status'] !== 200) {
                    $out['error'] = substr(wp_strip_all_tags((string) wp_remote_retrieve_body($response)), 0, 200);
                }
            }
        }
        update_option(self::LAST, $out, false);
        return $out;
    }

    /** @return array{time?:string, url?:string, status?:int, error?:string} */
    public static function last(): array
    {
        $last = get_option(self::LAST, []);
        return is_array($last) ? $last : [];
    }

    /** Plain words for a result, for admin notices. */
    public static function describe(array $r): string
    {
        if (($r['status'] ?? 0) === 200) {
            return 'Storefront refreshed (' . ($r['url'] ?? '') . '): the next visit shows the saved wheel.';
        }
        $why = (string) ($r['error'] ?? '');
        if (strpos($why, 'REVALIDATE_SECRET not set') !== false) {
            $why = 'the storefront has no REVALIDATE_SECRET. Add it in Vercel (same value as Settings → Headless storefront → Shared secret) and redeploy.';
        } elseif (($r['status'] ?? 0) === 401) {
            $why = 'the secrets differ. Vercel\'s REVALIDATE_SECRET must equal Settings → Headless storefront → Shared secret.';
        }
        return 'Storefront not refreshed' . (!empty($r['url']) ? ' (' . $r['url'] . ')' : '') . ': ' . $why . ' Changes still show within a minute.';
    }
}

add_action('plugins_loaded', ['Bracelance_Wheel_Refresh', 'boot'], 20);
