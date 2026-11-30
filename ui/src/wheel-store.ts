
/**
 * Small browser-side memory for the coupon wheel (localStorage / sessionStorage).
 * The server's spin log is the real record; this only keeps the page quick and
 * lets the bag pick up a won coupon by itself.
 */

function get(store: "local" | "session", key: string): string | null {
  try {
    return (store === "local" ? window.localStorage : window.sessionStorage).getItem(key);
  } catch {
    return null;
  }
}

function set(store: "local" | "session", key: string, value: string | null): void {
  try {
    const s = store === "local" ? window.localStorage : window.sessionStorage;
    if (value === null) s.removeItem(key);
    else s.setItem(key, value);
  } catch {
    // Private mode: the wheel just won't remember.
  }
}

/** A first-party cookie the cart (PHP) reads: the browser id, armed and tried codes. */
function setCookie(name: string, value: string): void {
  try {
    const secure = window.location.protocol === "https:" ? "; secure" : "";
    document.cookie = `${name}=${encodeURIComponent(value)}; path=/; max-age=${400 * 86400}; samesite=lax${secure}`;
  } catch {}
}

/** This browser's own id (the server also sets a device cookie). Mirrored in bw_cid for the cart. */
export function clientId(): string {
  let id = get("local", "lw_id");
  if (!id || !/^[A-Za-z0-9_-]{16,64}$/.test(id)) {
    id = (crypto.randomUUID?.() ?? `${Date.now()}${Math.random()}`).replace(/[^A-Za-z0-9]/g, "").slice(0, 32).padEnd(16, "0");
    set("local", "lw_id", id);
  }
  if (!document.cookie.includes(`bw_cid=${id}`)) setCookie("bw_cid", id);
  return id;
}

/* ---------------- Won coupons (auto-apply) ---------------- */

export type SavedCoupon = { code: string; title: string; expires: string | null; min: number };

const COUPON_EVENT = "lw-coupons";

export function savedCoupons(): SavedCoupon[] {
  try {
    const list = JSON.parse(get("local", "lw_coupons") ?? "[]") as SavedCoupon[];
    const now = Date.now();
    return Array.isArray(list) ? list.filter((c) => c && typeof c.code === "string" && (!c.expires || Date.parse(c.expires) > now)) : [];
  } catch {
    return [];
  }
}

export function saveCoupon(c: SavedCoupon): void {
  const list = savedCoupons().filter((x) => x.code.toLowerCase() !== c.code.toLowerCase());
  list.unshift(c);
  set("local", "lw_coupons", JSON.stringify(list.slice(0, 10)));
  window.dispatchEvent(new Event(COUPON_EVENT));
}

export function replaceCoupons(list: SavedCoupon[]): void {
  set("local", "lw_coupons", JSON.stringify(list.slice(0, 10)));
  window.dispatchEvent(new Event(COUPON_EVENT));
}

export function onCouponsChange(cb: () => void): () => void {
  window.addEventListener(COUPON_EVENT, cb);
  window.addEventListener("storage", cb);
  return () => {
    window.removeEventListener(COUPON_EVENT, cb);
    window.removeEventListener("storage", cb);
  };
}

/**
 * Codes the shopper chose to use with "Shop with my coupon". Only these go into the
 * bag by themselves; copying a code (or just winning it) never applies it.
 */
export function armed(code: string): boolean {
  return (get("local", "lw_arm") ?? "").split(",").includes(code.toLowerCase());
}

export function armCoupon(code: string): void {
  if (!code) return;
  const all = (get("local", "lw_arm") ?? "").split(",").filter((c) => c && c !== code.toLowerCase());
  all.push(code.toLowerCase());
  set("local", "lw_arm", all.slice(-20).join(","));
  setCookie("bw_arm", all.slice(-20).join(","));
  window.dispatchEvent(new Event(COUPON_EVENT));
}

/** Codes the bag already tried by itself: never added again (the shopper may have removed it). */
export function autoTried(code: string): boolean {
  return (get("local", "lw_auto") ?? "").split(",").includes(code.toLowerCase());
}

export function markAutoTried(code: string): void {
  const all = (get("local", "lw_auto") ?? "").split(",").filter(Boolean);
  all.push(code.toLowerCase());
  set("local", "lw_auto", all.slice(-20).join(","));
  setCookie("bw_auto", all.slice(-20).join(","));
}

/* ---------------- When to show ---------------- */

/** Page views so far (all visits); counted once per path change. */
export function countView(): number {
  const n = (Number(get("local", "lw_views")) || 0) + 1;
  set("local", "lw_views", String(n));
  return n;
}

export function views(): number {
  return Number(get("local", "lw_views")) || 0;
}

/** Closed without spinning, or hidden with ×: until when (ms). */
export function snoozedUntil(kind: "auto" | "button"): number {
  return Number(get("local", `lw_snooze_${kind}`)) || 0;
}

export function snooze(kind: "auto" | "button", days: number): void {
  set("local", `lw_snooze_${kind}`, String(Date.now() + days * 86_400_000));
}

/**
 * Opened by itself at most once per campaign in this browser (not once per visit:
 * phones often start a fresh session, e.g. links opened from Messenger or a new tab).
 * After that the shopper opens it from the button.
 */
export function autoOpenedBefore(campaign: number): boolean {
  if (get("session", "lw_autoopened") === "1") return true;
  return (get("local", "lw_autoopen") ?? "").split(",").includes(String(campaign));
}

export function markAutoOpened(campaign: number): void {
  set("session", "lw_autoopened", "1");
  const all = (get("local", "lw_autoopen") ?? "").split(",").filter(Boolean);
  if (!all.includes(String(campaign))) all.push(String(campaign));
  set("local", "lw_autoopen", all.slice(-20).join(","));
}

/** "No spins left" for today (Dhaka date), so "Hide the button" needs no request. */
export function dhakaDay(): string {
  return new Date(Date.now() + 6 * 3_600_000).toISOString().slice(0, 10);
}

export function usedUpToday(campaign: number): boolean {
  return get("local", "lw_usedup") === `${campaign}:${dhakaDay()}`;
}

export function markUsedUp(campaign: number, used: boolean): void {
  set("local", "lw_usedup", used ? `${campaign}:${dhakaDay()}` : null);
}

/* ---------------- Preview (?wheel=preview) ---------------- */

export type Preview = { key: string; campaign: string } | null;

/** Read from the address once, then kept for the visit. */
export function readPreview(): Preview {
  try {
    const q = new URLSearchParams(window.location.search);
    if (q.get("wheel") === "preview") {
      const p = { key: q.get("key") || "1", campaign: q.get("campaign") || "" };
      set("session", "lw_preview", JSON.stringify(p));
      return p;
    }
    if (q.get("wheel") === "off") {
      set("session", "lw_preview", null);
      return null;
    }
    const saved = get("session", "lw_preview");
    return saved ? (JSON.parse(saved) as Preview) : null;
  } catch {
    return null;
  }
}

/* ---------------- Reset (?wheel=reset, testing) ---------------- */

/** The key from a reset link (?wheel=reset&key=…), or "" when this isn't one. */
export function readResetKey(): string {
  try {
    const q = new URLSearchParams(window.location.search);
    return q.get("wheel") === "reset" ? q.get("key") || "" : "";
  } catch {
    return "";
  }
}

/** Forgets everything the wheel keeps on this device except the browser's own id. */
export function clearWheelStorage(): void {
  for (const store of ["local", "session"] as const) {
    try {
      const s = store === "local" ? window.localStorage : window.sessionStorage;
      const keys: string[] = [];
      for (let i = 0; i < s.length; i++) {
        const k = s.key(i);
        if (k && k.startsWith("lw_") && k !== "lw_id") keys.push(k);
      }
      keys.forEach((k) => s.removeItem(k));
    } catch {}
  }
  for (const name of ["bw_arm", "bw_auto"]) {
    try {
      document.cookie = `${name}=; path=/; max-age=0`;
    } catch {}
  }
}

/** The result line shown once after a reset reloads the page. */
export function takeResetNote(): string {
  const note = get("session", "lw_reset_note") ?? "";
  if (note) set("session", "lw_reset_note", null);
  return note;
}

export function setResetNote(note: string): void {
  set("session", "lw_reset_note", note);
}
