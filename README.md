# Bracelance Wheel

Spin-the-wheel coupons for **bracelance.com**, a classic WooCommerce site on the
Flatsome theme. It is one WordPress plugin that does everything inside WordPress:
campaigns, prizes and the server-side spin, the popup on the shop's pages, and the
cart. It started as a copy of Lunettes Wheel 0.3.0 (lunettes-storefront repo) on
30 Nov 2026 and is maintained separately, so a change to one shop never ships to
the other.

```
plugin/    the WordPress plugin (zip this folder as bracelance-wheel/)
ui/        source of the popup, built into plugin/assets/ (esbuild + Preact compat)
scripts/   build-zip.mjs: plugin/ → public/bracelance-wheel/bracelance-wheel.zip + version.json
```

## Working on it

- PHP: edit `plugin/`, then `npm run lint:php`.
- Popup: edit `ui/src/`, then `npm run ui` (typecheck + build) and **commit the
  built `plugin/assets/wheel.js` and `wheel.css`**.
- Package: `npm run build` writes the installable zip to `public/bracelance-wheel/`.
  Install it in wp-admin → Plugins → Add New → Upload.
- Bump `Version:` and `BRACELANCE_WHEEL_VERSION` in `plugin/bracelance-wheel.php`
  for every release, or self-updates won't pick it up.

## How it works

- **Backend** (`campaigns.php`, `spins.php`, `coupons.php`, `admin.php`):
  WooCommerce → Bracelance Wheel. Campaigns with dates and priority, up to 12
  weighted prizes with stock, 24 preset themes plus a Custom theme, limits per
  visitor (device cookie `bw_dev`, browser id, account, phone, soft IP cap), one
  single-use coupon per win (`BW-` codes) bound to the winner's account or phone and
  checked at checkout, a cap on unused coupons held at once, a daily clean-up of
  expired unused coupons, and a spin log. REST namespace `bracelance-wheel/v1`
  (`config`, `state`, `spin`, `claim`, `reset`). Signed-in shoppers are known from the
  normal WordPress login (REST nonce).
- **Popup** (`frontend.php` + `plugin/assets/`): a tiny loader on every page except
  checkout and order-received asks `config`. Only when a campaign is running, or for
  a `?wheel=preview` / `?wheel=reset` link from Settings, it loads the popup
  (~27 KB gzipped). Bracelance's colours and fonts and a shield against Flatsome's
  styles live in `ui/src/bracelance.css`.
- **Cart**: the popup mirrors the browser id, "Shop with my coupon" codes and
  already-tried codes into cookies (`bw_cid`, `bw_arm`, `bw_auto`). On page loads
  the plugin applies an armed coupon once the cart reaches its minimum (only into a
  cart without a coupon, once per code), and shows "Won on the wheel" with Apply
  above the cart totals.
- **Updates**: Settings → Update source. Point it at any https address that serves
  this repo's `public/` (for example a Vercel project for this repo; `vercel.json`
  is ready). Empty means no self-updates: upload new zips by hand.
- **Later, a Next.js storefront for Bracelance**: Settings → Headless storefront
  (address + shared secret). The REST API then also accepts `X-Wheel-Device`,
  `X-Wheel-Secret` with `X-Wheel-Visitor-Ip`, and a sign-in token in `X-Wheel-Auth`
  (turned into a user id by the `bracelance_wheel_user_from_token` filter), and
  saving in wp-admin refreshes the storefront's cache (`POST /api/revalidate/`).
