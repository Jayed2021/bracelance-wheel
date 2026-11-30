/**
 * Talks to the Bracelance Wheel plugin's REST API (namespace bracelance-wheel/v1)
 * straight from the browser. The plugin puts the details on the page
 * (window.BracelanceWheelData, see frontend.php).
 *
 * Signed-in shoppers: WordPress needs the REST nonce (X-WP-Nonce) to know who is
 * asking. A page served from a cache can carry a stale one; WordPress then answers
 * rest_cookie_invalid_nonce, and we fetch a fresh nonce once and try again.
 */

export type WheelData = {
  api: string;
  nonce: string;
  ajax: string;
  page: "home" | "shop" | "product" | "cart" | "other";
  shop: string;
  css: string;
  js: string;
};

declare global {
  interface Window {
    BracelanceWheelData?: WheelData;
  }
}

export function data(): WheelData {
  return (
    window.BracelanceWheelData ?? { api: "/wp-json/bracelance-wheel/v1/", nonce: "", ajax: "/wp-admin/admin-ajax.php", page: "other", shop: "/shop/", css: "", js: "" }
  );
}

export function wheelUrl(path: string, query?: URLSearchParams): string {
  const base = data().api;
  const q = query?.toString() ?? "";
  const url = base + path;
  if (!q) return url;
  return url + (url.includes("?") ? "&" : "?") + q;
}

let freshNonce: Promise<string> | null = null;

async function refreshNonce(): Promise<string> {
  freshNonce ??= fetch(`${data().ajax}?action=rest-nonce`, { credentials: "same-origin", cache: "no-store" })
    .then((r) => (r.ok ? r.text() : ""))
    .then((t) => {
      const n = /^[a-f0-9]{6,20}$/i.test(t.trim()) ? t.trim() : "";
      data().nonce = n;
      return n;
    })
    .catch(() => "");
  return freshNonce;
}

/** fetch() against the plugin: path is "config", "state", "spin", "claim" or "reset". */
export async function wheelFetch(path: string, init: { query?: URLSearchParams; body?: unknown } = {}): Promise<Response> {
  const go = (nonce: string) =>
    fetch(wheelUrl(path, init.query), {
      method: init.body !== undefined ? "POST" : "GET",
      credentials: "same-origin",
      cache: "no-store",
      headers: {
        Accept: "application/json",
        ...(init.body !== undefined ? { "Content-Type": "application/json" } : {}),
        ...(nonce ? { "X-WP-Nonce": nonce } : {}),
      },
      body: init.body !== undefined ? JSON.stringify(init.body) : undefined,
    });
  const res = await go(data().nonce);
  if (res.status === 403 && data().nonce) {
    const body = (await res.clone().json().catch(() => null)) as { code?: string } | null;
    if (body?.code === "rest_cookie_invalid_nonce") return go(await refreshNonce());
  }
  return res;
}
