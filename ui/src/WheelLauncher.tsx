
import { useEffect, useRef, useState } from "react";
import { data, wheelFetch } from "./api";
import type { WheelConfig } from "./wheel-types";
import type { WheelState } from "./Wheel";
import {
  autoOpenedBefore,
  clearWheelStorage,
  clientId,
  countView,
  markAutoOpened,
  readPreview,
  readResetKey,
  setResetNote,
  snoozedUntil,
  takeResetNote,
  usedUpToday,
  views,
  type Preview,
} from "./wheel-store";

const nowMs = () => Date.now();

import Wheel from "./Wheel";

/**
 * Decides whether the coupon wheel shows on this page (layout, every page):
 * the campaign from /api/wheel/ (fetched on every page load, so a change saved in
 * wp-admin shows on the next one), its pages
 * (home, shop/category, product, bag; never checkout), page views first, a
 * hidden button, spins used up ("Hide the button"), and opening by itself
 * (after X seconds or on exit intent, at most once per campaign in this browser).
 * Preview (?wheel=preview&key=…): shows on every page but checkout, nothing hidden.
 * Reset (?wheel=reset&key=…, the testing link in wp-admin): this device's spins
 * and unused coupons are reset on the server, the wheel's storage here is cleared,
 * and the page reloads as a normal shopper with a one-line result.
 */
export function WheelLauncher({ prefetched }: { prefetched?: WheelConfig | null }) {
  const [preview, setPreview] = useState<Preview | undefined>(undefined);
  const [config, setConfig] = useState<WheelConfig | null>(null);
  const [state, setState] = useState<WheelState | null>(null);
  const [seen, setSeen] = useState(0);
  const [hidden, setHidden] = useState(false);
  const [openSignal, setOpenSignal] = useState(0);
  const [note, setNote] = useState("");
  const stateFor = useRef(0);

  // The plugin never loads the wheel on checkout or order-received pages.
  const checkout = false;
  const kind = data().page;

  useEffect(() => {
    const resetKey = readResetKey();
    if (!resetKey) {
      // eslint-disable-next-line react-hooks/set-state-in-effect -- reads the address and sessionStorage once after load
      setNote(takeResetNote());
      setPreview(readPreview());
      return;
    }
    const done = (line: string) => {
      setResetNote(line);
      const url = new URL(window.location.href);
      url.searchParams.delete("wheel");
      url.searchParams.delete("key");
      window.location.replace(url.toString());
    };
    wheelFetch("reset", { body: { preview: resetKey, client: clientId() } })
      .then(async (r) => {
        const b = (await r.json().catch(() => ({}))) as { reset?: number; couponsDeleted?: number; message?: string };
        if (!r.ok) return done(`Wheel not reset: ${b.message ?? "please try again."}`);
        if (typeof b.reset !== "number") return done("Wheel not reset: the Bracelance Wheel plugin did not answer as expected.");
        clearWheelStorage();
        done(`Wheel reset for this device: ${b.reset ?? 0} spin(s) cleared, ${b.couponsDeleted ?? 0} unused coupon(s) deleted.`);
      })
      .catch(() => done("Wheel not reset: no answer. Please try again."));
  }, []);

  useEffect(() => {
    if (!note) return;
    const t = window.setTimeout(() => setNote(""), 8000);
    return () => window.clearTimeout(t);
  }, [note]);

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect -- counts this page view in localStorage
    if (!checkout) setSeen(countView());
  }, [checkout]);

  // Campaign
  useEffect(() => {
    if (preview === undefined) return;
    const q = new URLSearchParams();
    if (preview) {
      q.set("preview", preview.key);
      if (preview.campaign) q.set("campaign", preview.campaign);
    }
    let gone = false;
    if (!preview && prefetched) {
      // The loader already asked for the running campaign on this page load.
      setConfig(prefetched);
      return;
    }
    // Asked on every page load, so a change saved in wp-admin shows on the next one.
    wheelFetch("config", { query: q })
      .then((r) => (r.ok ? (r.json() as Promise<WheelConfig>) : null))
      .then((c) => {
        if (gone || !c) return;
        setConfig(c);
      })
      .catch(() => {});
    return () => {
      gone = true;
    };
  }, [preview, prefetched]);

  const campaign = config?.active ? config.campaign : undefined;
  const pageOk =
    !!campaign &&
    !checkout &&
    (preview ? true : kind === "home" ? campaign.show.home : kind === "shop" ? campaign.show.shop : kind === "product" ? campaign.show.product : kind === "cart" ? campaign.show.cart : false);
  // localStorage rules, read once the page view is counted (seen > 0, in the browser only).
  const rulesOk =
    !!campaign &&
    seen > 0 &&
    (!!preview ||
      (Math.max(seen, views()) >= campaign.show.views &&
        snoozedUntil("button") < nowMs() &&
        !(campaign.usedUp === "hide" && usedUpToday(campaign.id))));
  const show = pageOk && rulesOk && !hidden;

  // This visitor's spins and coupons, once per campaign.
  useEffect(() => {
    if (!show || !campaign || stateFor.current === campaign.id) return;
    stateFor.current = campaign.id;
    const q = new URLSearchParams({ client: clientId() });
    if (preview) {
      q.set("preview", preview.key);
      if (preview.campaign) q.set("campaign", preview.campaign);
    }
    wheelFetch("state", { query: q })
      .then((r) => (r.ok ? (r.json() as Promise<WheelState & { active?: boolean }>) : null))
      .then((s) => {
        if (!s || s.active === false) return;
        if (!preview && campaign.usedUp === "hide" && s.left <= 0 && !s.coupons.length && !s.pending.length) setHidden(true);
        else setState(s);
      })
      .catch(() => {
        stateFor.current = 0;
      });
  }, [show, campaign, preview]);

  // Opening by itself
  useEffect(() => {
    if (!show || !campaign || !state || state.left <= 0 || campaign.show.auto === "off") return;
    if (autoOpenedBefore(campaign.id) || snoozedUntil("auto") > Date.now()) return;
    const fire = () => {
      if (autoOpenedBefore(campaign.id)) return;
      markAutoOpened(campaign.id);
      setOpenSignal((n) => n + 1);
    };
    if (campaign.show.auto === "delay") {
      const t = window.setTimeout(fire, campaign.show.delay * 1000);
      return () => window.clearTimeout(t);
    }
    // Exit intent. Desktop: the mouse leaves through the top of the window.
    // Phones (no real exit intent): a quick scroll back up after reading down the page.
    const out = (e: MouseEvent) => {
      if (!e.relatedTarget && e.clientY <= 0) fire();
    };
    let lastY = window.scrollY, lastT = performance.now(), maxY = lastY;
    const scroll = () => {
      const y = window.scrollY, t = performance.now();
      maxY = Math.max(maxY, y);
      const v = (lastY - y) / Math.max(1, t - lastT); // px/ms upwards
      if (maxY > 600 && v > 1.6 && lastY - y > 40) fire();
      lastY = y;
      lastT = t;
    };
    document.addEventListener("mouseout", out);
    window.addEventListener("scroll", scroll, { passive: true });
    return () => {
      document.removeEventListener("mouseout", out);
      window.removeEventListener("scroll", scroll);
    };
  }, [show, campaign, state]);

  return (
    <>
      {note && (
        <div
          role="status"
          className="lw-note"
          onClick={() => setNote("")}
        >
          {note}
        </div>
      )}
      {show && campaign && state && (
        <Wheel
          key={campaign.id}
          campaign={campaign}
          preview={preview ?? null}
          initial={state}
          openSignal={openSignal}
          lift={kind === "product"}
          onHide={() => setHidden(true)}
          onState={setState}
        />
      )}
    </>
  );
}
