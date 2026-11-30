
import { useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from "react";
import type { WheelCampaign } from "./wheel-types";
import { themeDecoration, themeEffect, themeStyleVars } from "./wheel-themes";
import { data, wheelFetch } from "./api";
import { armCoupon, clientId, markUsedUp, saveCoupon, snooze, type Preview, type SavedCoupon } from "./wheel-store";
import { ThemeDecoration } from "./ThemeDecoration";
import { ThemeEffect } from "./ThemeEffect";

/**
 * The coupon wheel: launcher button + sheet (phone) / dialog (desktop).
 * Ported from the approved prototype's LunWheel script: swipe with resistance,
 * flick speed, ease-out landing with a small overshoot and settle, a pointer that
 * flaps on every slice edge, sound off by default (tick + chime, vibration),
 * copy with fallbacks, reduced motion (no spin, the result shows at once).
 *
 * The server picks the prize (POST bracelance-wheel/v1/spin): the wheel starts turning at
 * the flick's speed right away and steers onto the server's slice once it answers.
 */

export type WheelState = {
  left: number;
  coupons: SavedCoupon[];
  pending: { spin: number; title: string }[];
  signedIn: boolean;
  knownPhone: boolean;
};

type Result = {
  spin: number;
  title: string;
  retry: boolean;
  code?: string;
  expires?: string | null;
  min?: number;
  needPhone: boolean;
};

type Phase = "closed" | "open" | "spinning" | "won" | "code" | "lost" | "used" | "coupons";

const ico = {
  close: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round"><path d="M6 6l12 12M18 6L6 18" /></svg>,
  soundOff: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"><path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4z" /><path d="M16 9.5l5 5M21 9.5l-5 5" /></svg>,
  soundOn: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"><path d="M4 9.5h3.5L12 5.5v13l-4.5-4H4z" /><path d="M15.5 9a4.2 4.2 0 010 6M18 6.5a7.8 7.8 0 010 11" /></svg>,
  copy: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><rect x="8" y="8" width="12" height="12" rx="2.5" /><path d="M16 8V6a2 2 0 00-2-2H6a2 2 0 00-2 2v8a2 2 0 002 2h2" /></svg>,
  check: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4" strokeLinecap="round" strokeLinejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5" /></svg>,
  bag: <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"><path d="M5 8h14l-1 12H6z" /><path d="M9 8V6.5a3 3 0 016 0V8" /></svg>,
};

const pt = (c: number, r: number, deg: number): [number, number] => {
  const a = (deg * Math.PI) / 180;
  return [c + r * Math.sin(a), c - r * Math.cos(a)];
};
const f2 = (n: number) => n.toFixed(2);

/* ---------------- sound (off by default) ---------------- */

let actx: AudioContext | null = null;
function audio(): AudioContext | null {
  try {
    const A = window.AudioContext ?? (window as unknown as { webkitAudioContext?: typeof AudioContext }).webkitAudioContext;
    actx = actx ?? (A ? new A() : null);
    return actx;
  } catch {
    return null;
  }
}
function tickSound(strength: number) {
  const a = audio();
  if (!a) return;
  try {
    const t = a.currentTime, len = 0.018;
    const buf = a.createBuffer(1, Math.ceil(a.sampleRate * len), a.sampleRate);
    const d = buf.getChannelData(0);
    for (let i = 0; i < d.length; i++) d[i] = (Math.random() * 2 - 1) * Math.pow(1 - i / d.length, 4);
    const src = a.createBufferSource();
    src.buffer = buf;
    const bp = a.createBiquadFilter();
    bp.type = "bandpass";
    bp.frequency.value = 2400;
    bp.Q.value = 1.4;
    const g = a.createGain();
    g.gain.value = 0.25 + 0.35 * strength;
    src.connect(bp).connect(g).connect(a.destination);
    src.start(t);
  } catch {}
}
function chime() {
  const a = audio();
  if (!a) return;
  try {
    const t = a.currentTime;
    [659.25, 987.77].forEach((f, k) => {
      const o = a.createOscillator(), g = a.createGain();
      o.type = "sine";
      o.frequency.value = f;
      g.gain.setValueAtTime(0, t + k * 0.09);
      g.gain.linearRampToValueAtTime(0.18, t + k * 0.09 + 0.01);
      g.gain.exponentialRampToValueAtTime(0.0001, t + k * 0.09 + 0.6);
      o.connect(g).connect(a.destination);
      o.start(t + k * 0.09);
      o.stop(t + k * 0.09 + 0.7);
    });
  } catch {}
}

/* ---------------- drawings ---------------- */

function WheelSvg({ slices, game, sheet }: { slices: WheelCampaign["slices"]; game: "dial" | "arc"; sheet: "light" | "dark" }) {
  const n = slices.length, slice = 360 / n, C = 200;
  const o = game === "arc" ? { R: 186, lr: 0.78, gap: 26, bulb: 2.4 } : { R: 178, lr: 0.68, gap: 20, bulb: 3 };
  const R = o.R;
  return (
    <svg viewBox="0 0 400 400" aria-hidden="true">
      <circle className="lw-ring" cx="200" cy="200" r={R + 14} />
      {game === "dial" && sheet === "dark" && <circle className="lw-ring2" cx="200" cy="200" r={R + 6} />}
      {slices.map((p, i) => {
        const a1 = i * slice - slice / 2, a2 = a1 + slice;
        const [x1, y1] = pt(C, R, a1), [x2, y2] = pt(C, R, a2);
        const cls = p.hero ? "lw-shero" : i % 2 ? "lw-s1" : "lw-s0";
        const ly = C - R * o.lr;
        const fs = n <= 8 ? (p.big.length > 3 ? 26 : 30) : p.big.length > 3 ? 20 : 24;
        return (
          <g key={i} className={`lw-slice ${cls}`} data-i={i}>
            <path d={`M200 200L${f2(x1)} ${f2(y1)}A${R} ${R} 0 0 1 ${f2(x2)} ${f2(y2)}Z`} />
            <g transform={`rotate(${i * slice} 200 200)`} opacity={p.retry ? 0.6 : undefined}>
              <text className="lw-lbl" x="200" y={ly} textAnchor="middle" fontSize={fs}>{p.big}</text>
              <text className="lw-lbl2" x="200" y={ly + o.gap} textAnchor="middle">{p.small}</text>
            </g>
          </g>
        );
      })}
      {slices.map((_, i) => {
        const [x, y] = pt(C, R, i * slice - slice / 2);
        return <line key={`s${i}`} className="lw-sep" x1="200" y1="200" x2={f2(x)} y2={f2(y)} strokeWidth="1" />;
      })}
      {Array.from({ length: n * 2 }, (_, i) => {
        const [x, y] = pt(C, R + 7, (i * 360) / (n * 2));
        return <circle key={`b${i}`} className={`lw-bulb${i % 2 ? "" : " on"}`} cx={f2(x)} cy={f2(y)} r={o.bulb} />;
      })}
    </svg>
  );
}

function MiniSvg() {
  return (
    <svg viewBox="0 0 40 40" aria-hidden="true">
      <circle cx="20" cy="20" r="19.5" fill="var(--color-surface)" />
      {Array.from({ length: 8 }, (_, i) => {
        const [x1, y1] = pt(20, 17, i * 45), [x2, y2] = pt(20, 17, i * 45 + 45);
        const f = i === 0 ? "var(--color-sale)" : i % 2 ? "var(--color-ink)" : "var(--color-sunken)";
        return <path key={i} d={`M20 20L${f2(x1)} ${f2(y1)}A17 17 0 0 1 ${f2(x2)} ${f2(y2)}Z`} fill={f} />;
      })}
      <circle cx="20" cy="20" r="5" fill="var(--color-surface)" />
    </svg>
  );
}

function PeekSvg() {
  return (
    <svg viewBox="0 0 150 150" aria-hidden="true">
      <circle cx="75" cy="75" r="75" fill="var(--color-ink)" />
      {Array.from({ length: 8 }, (_, i) => {
        const [x1, y1] = pt(75, 68, i * 45), [x2, y2] = pt(75, 68, i * 45 + 45);
        const f = i === 6 ? "var(--color-ink-2)" : i % 2 ? "var(--color-surface)" : "var(--color-sunken)";
        return <path key={i} d={`M75 75L${f2(x1)} ${f2(y1)}A68 68 0 0 1 ${f2(x2)} ${f2(y2)}Z`} fill={f} stroke="var(--color-line-strong)" strokeWidth=".6" />;
      })}
      <circle cx="75" cy="75" r="12" fill="var(--color-ink)" />
    </svg>
  );
}

/* ---------------- helpers ---------------- */

function timeLeft(expires: string | null | undefined, now: number): string {
  if (!expires) return "";
  const ms = Date.parse(expires) - now;
  if (!(ms > 0)) return "Expired";
  const m = Math.floor(ms / 60_000);
  if (m < 60) return `Use within ${Math.max(1, m)} min`;
  const h = Math.floor(m / 60);
  return h < 72 ? `Use within ${h} h ${m % 60} min` : `Use within ${Math.round(h / 24)} days`;
}

/** Bangladesh mobile number → 01XXXXXXXXX, or "" */
export function bdPhone(raw: string): string {
  let d = raw.replace(/\D/g, "");
  if (d.startsWith("880")) d = d.slice(2);
  if (d.length === 10 && d.startsWith("1")) d = "0" + d;
  return /^01[3-9]\d{8}$/.test(d) ? d : "";
}

async function post<T>(url: string, body: unknown): Promise<{ ok: boolean; status: number; data: T & { message?: string; state?: unknown } }> {
  try {
    const res = await wheelFetch(url, { body });
    const data = (await res.json().catch(() => ({}))) as T & { message?: string };
    return { ok: res.ok, status: res.status, data };
  } catch {
    return { ok: false, status: 0, data: { message: "No connection. Check your internet and try again." } as T & { message?: string } };
  }
}

async function copyText(code: string, el: HTMLElement | null): Promise<boolean> {
  let ok = false;
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(code);
      ok = true;
    }
  } catch {}
  if (!ok) {
    // In-app browsers / older iPhones: a hidden textarea + execCommand.
    try {
      const ta = document.createElement("textarea");
      ta.value = code;
      ta.setAttribute("readonly", "");
      ta.style.cssText = "position:fixed;top:0;left:0;opacity:0;font-size:16px";
      document.body.appendChild(ta);
      ta.select();
      ta.setSelectionRange(0, code.length);
      ok = document.execCommand("copy");
      ta.remove();
    } catch {}
  }
  if (!ok && el) {
    // Last resort: select the code so a long-press copies it.
    const r = document.createRange();
    r.selectNodeContents(el);
    const sel = window.getSelection();
    sel?.removeAllRanges();
    sel?.addRange(r);
  }
  return ok;
}

function CodeBox({ code, sheetCopied, onCopied }: { code: string; sheetCopied?: boolean; onCopied?: () => void }) {
  const ref = useRef<HTMLDivElement>(null);
  const [state, setState] = useState<"idle" | "copied" | "manual">(sheetCopied ? "copied" : "idle");
  const shown = code.toUpperCase();
  return (
    <div className={state === "copied" ? "lw-copied" : undefined}>
      <div className="lw-codebox">
        <div className="lw-code" ref={ref} tabIndex={0} aria-label="Coupon code">{shown}</div>
        <button
          className="lw-copy"
          type="button"
          onClick={async () => {
            const ok = await copyText(shown, ref.current);
            setState(ok ? "copied" : "manual");
            if (ok) onCopied?.();
          }}
        >
          {state === "copied" ? ico.check : ico.copy}
          <span>{state === "copied" ? "Copied" : "Copy"}</span>
        </button>
      </div>
      <p className="lw-copyhelp" aria-live="polite">
        {state === "copied" ? "Copied. Paste it at checkout, or let us add it." : state === "manual" ? "Press and hold the code to copy it." : ""}
      </p>
    </div>
  );
}

/* ---------------- the wheel ---------------- */

export function Wheel({
  campaign,
  preview,
  initial,
  openSignal,
  lift,
  onHide,
  onState,
}: {
  campaign: WheelCampaign;
  preview: Preview;
  initial: WheelState;
  /** Changes when the wheel should open by itself (auto-open). */
  openSignal: number;
  /** A fixed bar sits at the bottom of the page (product page on phones). */
  lift: boolean;
  onHide: () => void;
  /** Hands every change back to the launcher, so the wheel on the next page starts from it. */
  onState?: (s: WheelState) => void;
}) {
  const { look, slices } = campaign;
  const n = slices.length, sliceDeg = 360 / n;
  const isArc = look.game === "arc";
  const themeVars = themeStyleVars(look.theme, campaign.customTheme) as React.CSSProperties;
  const decoration = themeDecoration(look.theme, campaign.customTheme);
  const { effect: themeFx, accent: themeAccent } = themeEffect(look.theme, campaign.customTheme);

  const [phase, setPhaseState] = useState<Phase>("closed");
  const phaseRef = useRef<Phase>("closed");
  const setPhase = useCallback((p: Phase) => {
    phaseRef.current = p;
    setPhaseState(p);
  }, []);
  const [state, setState] = useState<WheelState>(initial);
  useEffect(() => {
    onState?.(state);
  }, [state, onState]);
  const [result, setResult] = useState<Result | null>(null);
  const [status, setStatus] = useState<{ text: string; strong?: string; error?: boolean; nudge?: number }>({ text: " to spin it", strong: "Swipe the wheel" });
  const [phone, setPhone] = useState("");
  const [phoneError, setPhoneError] = useState("");
  const [busy, setBusy] = useState(false);
  const [sound, setSound] = useState(false);
  const soundRef = useRef(false);
  const [desk, setDesk] = useState(false);
  const [reducedMotion, setReducedMotion] = useState(false);
  // Desktop always keeps a tap-to-spin target; "swipe only" only removes it on phones/tablets.
  const swipeOnlyMobile = campaign.mobileSpin === "swipe_only" && !desk;
  const [idle, setIdle] = useState(true);
  const [hint, setHint] = useState(true);
  const [hiddenBtn, setHiddenBtn] = useState(false);
  const [now, setNow] = useState(() => Date.now());

  const vpRef = useRef<HTMLDivElement>(null);
  const rotRef = useRef<HTMLDivElement>(null);
  const stageRef = useRef<HTMLDivElement>(null);
  const pointerRef = useRef<HTMLDivElement>(null);
  const panelRef = useRef<HTMLDivElement>(null);
  const rotation = useRef(0);
  const lastTick = useRef<number | null>(null);
  const anim = useRef<number | null>(null);
  const reduce = useRef(false);
  const bulbPhase = useRef(0);
  const retriedOnce = useRef(false);
  const spun = useRef(false);

  const knownPhone = state.knownPhone || state.signedIn;
  const needPhoneFirst = campaign.phone === "before_spin" && !knownPhone;

  /* sizes, reduced motion, timers */
  useEffect(() => {
    const mq = window.matchMedia("(min-width: 768px)");
    const rm = window.matchMedia("(prefers-reduced-motion: reduce)");
    const upd = () => {
      setDesk(mq.matches);
      reduce.current = rm.matches;
      setReducedMotion(rm.matches);
    };
    upd();
    mq.addEventListener("change", upd);
    rm.addEventListener("change", upd);
    return () => {
      mq.removeEventListener("change", upd);
      rm.removeEventListener("change", upd);
    };
  }, []);
  useEffect(() => {
    if (phase === "closed") return;
    const t = window.setInterval(() => setNow(Date.now()), 30_000);
    return () => window.clearInterval(t);
  }, [phase]);
  useEffect(() => () => {
    if (anim.current) cancelAnimationFrame(anim.current);
  }, []);

  /* rotation */
  const applyRot = useCallback(
    (deg: number, speed = 0) => {
      rotation.current = deg;
      const rot = rotRef.current;
      if (rot) {
        rot.style.transform = `rotate(${deg}deg)`;
        rot.classList.toggle("lw-fast", speed > 0.9);
      }
      const idx = Math.floor((deg + sliceDeg / 2) / sliceDeg);
      if (lastTick.current !== null && idx !== lastTick.current) {
        const p = pointerRef.current;
        if (p) {
          p.classList.add("lw-flap");
          requestAnimationFrame(() => requestAnimationFrame(() => p.classList.remove("lw-flap")));
        }
        if (soundRef.current) {
          tickSound(Math.min(1, (speed || 0.3) / 1.5));
          try {
            navigator.vibrate?.(4);
          } catch {}
        }
      }
      lastTick.current = idx;
    },
    [sliceDeg],
  );
  const chaseBulbs = () => {
    bulbPhase.current ^= 1;
    rotRef.current?.querySelectorAll(".lw-bulb").forEach((b, i) => b.classList.toggle("on", i % 2 === bulbPhase.current));
  };
  const dim = (i: number | null) => {
    const svg = rotRef.current?.querySelector("svg");
    svg?.classList.toggle("lw-dim", i !== null);
    rotRef.current?.querySelectorAll(".lw-slice").forEach((s) => s.classList.toggle("lw-win", i !== null && Number((s as HTMLElement).dataset.i) === i));
  };

  const refreshState = useCallback(async () => {
    const q = new URLSearchParams({ client: clientId() });
    if (preview) {
      q.set("preview", preview.key);
      if (preview.campaign) q.set("campaign", preview.campaign);
    }
    try {
      const res = await wheelFetch("state", { query: q });
      const s = (await res.json()) as WheelState & { active?: boolean };
      if (res.ok && s.active !== false) {
        setState(s);
        if (!preview) markUsedUp(campaign.id, s.left <= 0);
        return s;
      }
    } catch {}
    return null;
  }, [campaign.id, preview]);

  /* open / close */
  const open = useCallback(() => {
    setIdle(false);
    dim(null);
    // A previous spin (now finished) may have left "Spinning…" on screen; a fresh
    // open is always either ready-to-spin or out-of-spins, never mid-animation.
    setStatus({ text: " to spin it", strong: "Swipe the wheel" });
    setPhase(state.left > 0 ? "open" : "used");
    setHint(rotation.current === 0);
    document.documentElement.style.overflow = "hidden";
    window.setTimeout(() => panelRef.current?.focus({ preventScroll: true }), 300);
    // The server's count is the real one (another page or tab may have spun since).
    void refreshState().then((s) => {
      if (!s) return;
      if (s.left <= 0 && phaseRef.current === "open") setPhase("used");
      else if (s.left > 0 && phaseRef.current === "used") setPhase("open");
    });
  }, [state.left, setPhase, refreshState]);
  const close = useCallback(() => {
    if (anim.current) cancelAnimationFrame(anim.current);
    anim.current = null;
    // Closed without a spin: don't open by itself again for a while.
    if (!spun.current && campaign.show.snooze_days > 0) snooze("auto", campaign.show.snooze_days);
    setPhase("closed");
    setIdle(true);
    document.documentElement.style.overflow = "";
  }, [campaign.show.snooze_days, setPhase]);
  useEffect(() => () => {
    document.documentElement.style.overflow = "";
  }, []);
  // Open by itself only when the signal goes up while this wheel is showing. The
  // launcher keeps the count across pages, and the wheel mounts again on every page:
  // an open that already happened must not replay on the next page.
  const lastSignal = useRef(openSignal);
  useEffect(() => {
    if (openSignal <= lastSignal.current) return;
    lastSignal.current = openSignal;
    if (phaseRef.current === "closed") open();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [openSignal]);


  /* finish: the wheel stopped on the server's slice */
  const finish = useCallback(
    (r: Result & { slice: number; left: number }) => {
      anim.current = null;
      dim(r.slice);
      setResult(r);
      setState((s) => ({ ...s, left: r.left }));
      if (!preview) markUsedUp(campaign.id, r.left <= 0);
      if (r.retry) {
        setPhase("lost");
        retriedOnce.current = true;
        return;
      }
      if (soundRef.current) chime();
      if (r.code) {
        saveCoupon({ code: r.code, title: r.title, expires: r.expires ?? null, min: r.min ?? 0 });
        setPhase(campaign.phone === "optional" && !knownPhone ? "won" : "code");
        const won: SavedCoupon = { code: r.code, title: r.title, expires: r.expires ?? null, min: r.min ?? 0 };
        setState((x) => ({ ...x, coupons: [won, ...x.coupons.filter((c) => c.code.toLowerCase() !== won.code.toLowerCase())] }));
      } else {
        setPhase("won");
      }
    },
    [campaign.id, campaign.phone, knownPhone, preview, setPhase],
  );

  /* settle: the pointer catches on the peg and the wheel eases back into the slice */
  const settle = useCallback((target: number, r: Result & { slice: number; left: number }) => {
    const from = rotation.current, t0 = performance.now(), T = 520;
    const step = (nowT: number) => {
      const t = Math.min(1, (nowT - t0) / T);
      const e = t < 0.5 ? 2 * t * t : 1 - Math.pow(-2 * t + 2, 2) / 2;
      applyRot(from + (target - from) * e, 0.1);
      if (t < 1) anim.current = requestAnimationFrame(step);
      else finish(r);
    };
    anim.current = requestAnimationFrame(step);
  }, [applyRot, finish]);

  /* land: from the current rotation and speed onto slice `goal` (prototype's spin()) */
  const land = useCallback(
    (speed0: number, dir: number, r: Result & { slice: number; left: number }) => {
      const jitter = (Math.random() - 0.5) * sliceDeg * 0.6;
      const goalMod = (((-r.slice * sliceDeg + jitter) % 360) + 360) % 360;
      const rot0 = rotation.current;
      const cur = ((rot0 % 360) + 360) % 360;
      if (reduce.current) {
        applyRot(rot0 + ((goalMod - cur + 360) % 360));
        return finish(r);
      }
      const speed = Math.max(0.5, Math.min(speed0, 2.6));
      const k = 3; // ease-out power: start velocity = k*D/T matches the current speed
      const base = dir > 0 ? (goalMod - cur + 360) % 360 : -((cur - goalMod + 360) % 360);
      let T = 4200, D = (speed * T) / k;
      const turns = Math.max(2, Math.round((D - Math.abs(base)) / 360));
      D = Math.abs(base) + turns * 360;
      T = Math.min(6500, Math.max(3200, (k * D) / speed));
      const overshoot = sliceDeg * 0.22 * dir;
      const start = rot0, total = D * dir + overshoot, t0 = performance.now();
      let lastBulb = 0, prev = start, prevT = t0;
      const step = (nowT: number) => {
        const t = Math.min(1, (nowT - t0) / T);
        const p = 1 - Math.pow(1 - t, k);
        const deg = start + total * p;
        const sp = Math.abs(deg - prev) / Math.max(1, nowT - prevT);
        prev = deg;
        prevT = nowT;
        applyRot(deg, sp);
        if (nowT - lastBulb > 120) {
          chaseBulbs();
          lastBulb = nowT;
        }
        if (t < 1) anim.current = requestAnimationFrame(step);
        else settle(start + D * dir, r);
      };
      anim.current = requestAnimationFrame(step);
    },
    [applyRot, finish, settle, sliceDeg],
  );
  /* spin: turn at the flick's speed until the server answers, then land */
  const spin = useCallback(
    async (v0: number) => {
      if (phaseRef.current !== "open" || busy) return;
      let given = "";
      if (needPhoneFirst) {
        given = bdPhone(phone);
        if (!given) {
          setPhoneError("Please enter your phone number to spin.");
          return;
        }
      }
      if (anim.current) cancelAnimationFrame(anim.current);
      spun.current = true;
      setPhase("spinning");
      setHint(false);
      setStatus({ text: "Spinning…" });
      const dir = Math.sign(v0) || 1;
      let speed = Math.min(Math.abs(v0), 2.6);
      let answered = false;
      if (!reduce.current) {
        // Cruise while waiting for the server.
        let last = performance.now(), lastBulb = 0;
        const cruise = (t: number) => {
          if (answered) return;
          const dt = t - last;
          last = t;
          speed = Math.max(0.9, speed * Math.pow(0.9996, dt));
          applyRot(rotation.current + speed * dt * dir, speed);
          if (t - lastBulb > 120) {
            chaseBulbs();
            lastBulb = t;
          }
          anim.current = requestAnimationFrame(cruise);
        };
        anim.current = requestAnimationFrame(cruise);
      }
      const body: Record<string, unknown> = { campaign: campaign.id, client: clientId() };
      if (given) body.phone = given;
      if (preview) body.preview = preview.key;
      const res = await post<Result & { slice: number; left: number }>("spin", body);
      answered = true;
      if (anim.current) cancelAnimationFrame(anim.current);
      if (res.ok && typeof res.data.slice === "number") {
        land(speed, dir, res.data);
        return;
      }
      // Refused (no spins left, the wheel changed, no connection): slow down and stop.
      const stop = () => {
        anim.current = null;
        const msg = res.data.message ?? "Please try again.";
        if (res.status === 429) {
          void refreshState().then(() => setPhase("used"));
        } else {
          if (res.data && (res.data as { code?: string }).code === "bracelance_wheel_phone") setPhoneError(msg);
          setStatus({ text: msg, error: true });
          setPhase("open");
        }
      };
      if (reduce.current) return stop();
      const from = rotation.current, t0 = performance.now(), T = 900;
      const decel = (t: number) => {
        const p = Math.min(1, (t - t0) / T);
        applyRot(from + ((speed * T) / 2) * dir * (1 - Math.pow(1 - p, 2)), speed * (1 - p));
        if (p < 1) anim.current = requestAnimationFrame(decel);
        else stop();
      };
      anim.current = requestAnimationFrame(decel);
    },
    [applyRot, busy, campaign.id, land, needPhoneFirst, phone, preview, refreshState, setPhase],
  );

  /* swipe / flick with resistance */
  const drag = useRef<{ a: number; start: number; samples: [number, number][] } | null>(null);
  const angleAt = (e: ReactPointerEvent) => {
    const r = stageRef.current!.getBoundingClientRect();
    return (Math.atan2(e.clientY - (r.top + r.height / 2), e.clientX - (r.left + r.width / 2)) * 180) / Math.PI;
  };
  const onDown = (e: ReactPointerEvent<HTMLDivElement>) => {
    if (phaseRef.current !== "open" || (e.target as HTMLElement).closest(".lw-hub")) return;
    if (anim.current) cancelAnimationFrame(anim.current);
    e.currentTarget.setPointerCapture(e.pointerId);
    drag.current = { a: angleAt(e), start: rotation.current, samples: [[performance.now(), rotation.current]] };
    setHint(false);
  };
  const onMove = (e: ReactPointerEvent<HTMLDivElement>) => {
    const d0 = drag.current;
    if (!d0) return;
    const a = angleAt(e);
    let d = a - d0.a;
    if (d > 180) d -= 360;
    if (d < -180) d += 360;
    d0.a = a;
    const pulled = rotation.current - d0.start;
    const resist = 0.82 / (1 + Math.abs(pulled) / 540); // heavier the further you drag
    applyRot(rotation.current + d * resist, 0.2);
    const t = performance.now();
    d0.samples.push([t, rotation.current]);
    while (d0.samples.length > 2 && t - d0.samples[0][0] > 90) d0.samples.shift();
  };
  const onUp = () => {
    const d0 = drag.current;
    if (!d0) return;
    drag.current = null;
    const s = d0.samples, a = s[0], b = s[s.length - 1];
    const v = (b[1] - a[1]) / Math.max(16, b[0] - a[0]);
    if (Math.abs(v) < 0.3) {
      // Too gentle: ease back and nudge.
      const from = rotation.current, start = d0.start, t0 = performance.now();
      const step = (t: number) => {
        const p = Math.min(1, (t - t0) / 380);
        applyRot(from + (start - from) * (1 - Math.pow(1 - p, 3)));
        if (p < 1) anim.current = requestAnimationFrame(step);
        else anim.current = null;
      };
      anim.current = requestAnimationFrame(step);
      setStatus((st) => ({ text: " to spin", strong: "Flick it faster", nudge: (st.nudge ?? 0) + 1 }));
      return;
    }
    void spin(v);
  };

  /* claim */
  const claim = async (spinId: number, skip = false) => {
    if (skip && result?.code) return setPhase("code");
    const given = bdPhone(phone);
    if (!skip && !given && !knownPhone) {
      setPhoneError("Please enter a Bangladesh mobile number, like 01712-345678.");
      return;
    }
    setBusy(true);
    setPhoneError("");
    const res = await post<{ code: string; expires: string | null; min: number; title: string }>("claim", {
      spin: spinId,
      client: clientId(),
      phone: given,
    });
    setBusy(false);
    if (!res.ok || !res.data.code) {
      setPhoneError(res.data.message ?? "Please try again.");
      return;
    }
    const r = { ...(result ?? { spin: spinId, title: res.data.title, retry: false, needPhone: false }), ...res.data, needPhone: false };
    setResult(r);
    saveCoupon({ code: res.data.code, title: r.title, expires: res.data.expires, min: res.data.min ?? 0 });
    setPhase("code");
    void refreshState();
  };

  const again = () => {
    if (state.left <= 0) {
      close();
      return;
    }
    dim(null);
    setResult(null);
    setStatus({ text: " to spin it", strong: "Swipe the wheel" });
    setPhase("open");
  };

  /** "Shop with my coupon": the only way a won code goes into the bag by itself. */
  const shop = (code?: string | null) => {
    if (code) armCoupon(code);
    close();
    // From the homepage or the cart, take the shopper to the shop to fill the bag.
    const page = data().page;
    if ((page === "home" || page === "cart") && data().shop) window.location.href = data().shop;
  };

  const hideButton = () => {
    snooze("button", Math.max(1, campaign.show.snooze_days));
    setHiddenBtn(true);
    onHide();
  };

  /* "Your coupons": every unused coupon this shopper won, each with its own button */
  const backFromCoupons = () => setPhase(state.left > 0 ? "open" : "used");
  const couponTickets = (list: SavedCoupon[]) =>
    list.map((c) => (
      <div className="lw-ticket" key={c.code}>
        <div className="lw-mono lw-won-eyebrow">Your coupon</div>
        <div className="lw-prize lw-prize-sm">{c.title}</div>
        <CodeBox code={c.code} />
        <p className="lw-left">{timeLeft(c.expires, now)}{c.min > 0 ? ` · Min. order ৳${c.min.toLocaleString("en-IN")}` : ""}</p>
        <div className="lw-actions">
          <button className="lw-btn lw-btn-dark" type="button" onClick={() => shop(c.code)}>
            {ico.bag}
            {list.length > 1 ? "Shop with this coupon" : "Shop with my coupon"}
          </button>
        </div>
      </div>
    ));
  const showMine = state.coupons.length > 0 && phase !== "coupons" && phase !== "spinning" && phase !== "used";

  const st = phase === "closed" ? "" : `lw-open lw-st-${phase}`;
  const spinsLeft = state.left > 0 && (
    <p className="lw-terms lw-spinsleft">
      <b>{state.left}</b> spin{state.left === 1 ? "" : "s"} left today
    </p>
  );
  const terms = campaign.terms;
  const minText = result?.min ? `Min. order ৳${result.min.toLocaleString("en-IN")}` : "No minimum order";
  const statusEl = (
    <p key={status.nudge ?? 0} className={`lw-status${status.error ? " lw-error" : ""}${status.nudge ? " lw-nudge" : ""}`} aria-live="polite">
      {status.strong && <b>{status.strong}</b>}
      {status.text}
    </p>
  );

  const stage = (
    <div
      ref={stageRef}
      className={`lw-stage${hint && phase === "open" && !needPhoneFirst ? " lw-showhint" : ""}`}
      role="slider"
      aria-label="Coupon wheel. Swipe or press Spin."
      aria-valuenow={0}
      tabIndex={0}
      onPointerDown={onDown}
      onPointerMove={onMove}
      onPointerUp={onUp}
      onPointerCancel={onUp}
      onKeyDown={(e) => {
        if ((e.key === "Enter" || e.key === " ") && phaseRef.current === "open") {
          e.preventDefault();
          void spin(1.4);
        }
      }}
    >
      <div className="lw-pointer" ref={pointerRef}>
        <svg viewBox="0 0 30 40"><path className="lw-ptr" d="M15 38C11 30 3 21 3 13a12 12 0 0124 0c0 8-8 17-12 25z" /><circle className="lw-ptr-dot" cx="15" cy="13" r="4.5" /></svg>
      </div>
      <div className="lw-rot" ref={rotRef}>
        <WheelSvg slices={slices} game={look.game} sheet={look.sheet} />
      </div>
      {!swipeOnlyMobile && (
        <button className="lw-hub" type="button" aria-label="Spin the wheel" disabled={phase !== "open"} onClick={() => void spin(1.4)}>SPIN</button>
      )}
      <div className="lw-hint" aria-hidden="true">
        <svg viewBox="0 0 100 100">
          <g className="lw-finger">
            <g transform="translate(50 9)"><circle r="7.5" fill="var(--color-surface)" stroke="var(--color-ink)" strokeWidth="1.6" /><circle r="2.4" fill="var(--color-ink)" /></g>
          </g>
        </svg>
      </div>
    </div>
  );

  const phoneField = (label: string) => (
    <>
      <label className="lw-field">
        <span>+880</span>
        <input
          inputMode="tel"
          autoComplete="tel-national"
          placeholder="1XXX-XXXXXX"
          aria-label={label}
          value={phone}
          onChange={(e) => {
            setPhone(e.target.value);
            setPhoneError("");
          }}
          onKeyDown={(e) => {
            if (e.key === "Enter" && result && phase === "won") void claim(result.spin);
          }}
        />
      </label>
      {phoneError && <p className="lw-help lw-error" role="alert">{phoneError}</p>}
    </>
  );

  return (
    <div
      ref={vpRef}
      className={`lw-vp ${st}${idle ? " lw-idle" : ""}${desk ? " lw-desk" : ""}${lift ? " lw-lift" : ""}${hiddenBtn ? " lw-hidden" : ""}`}
      data-game={look.game}
      data-btn={look.button}
      data-sheet={look.sheet}
      data-theme={look.theme}
      style={themeVars}
      onKeyDown={(e) => {
        if (e.key === "Escape" && phaseRef.current !== "closed" && phaseRef.current !== "spinning") close();
      }}
    >
      {look.button === "peek" ? (
        <button className="lw-launch" type="button" aria-haspopup="dialog" onClick={open} aria-label="Spin and win a coupon">
          <span className="lw-mini"><PeekSvg /></span>
          <span className="lw-peek-label">Spin &amp; win ›</span>
        </button>
      ) : (
        <div className="lw-launch" role="presentation">
          <button type="button" aria-haspopup="dialog" onClick={open} style={{ display: "flex", alignItems: "center", gap: 8, flexDirection: look.button === "tab" ? "column" : "row" }}>
            <span className="lw-mini"><MiniSvg /></span>
            <span className="lw-tab-text">{look.button === "tab" ? "Spin & win" : "Spin for a coupon"}</span>
          </button>
          {look.button === "pill" && (
            <button type="button" className="lw-x" aria-label={`Hide for ${Math.max(1, campaign.show.snooze_days)} days`} onClick={hideButton}>×</button>
          )}
        </div>
      )}
      <div className="lw-scrim" onClick={() => phaseRef.current !== "spinning" && close()} />
      <div
        ref={panelRef}
        className="lw-panel"
        tabIndex={-1}
        role="dialog"
        aria-modal="true"
        aria-labelledby="lw-title"
        aria-hidden={phase === "closed"}
        inert={phase === "closed"}
      >
        <div className="lw-grab" />
        <div className="lw-head">
          <div className="lw-head-text">
            <div className="lw-mono lw-eyebrow">Bracelance wheel{preview ? " · preview" : ""}</div>
            <h2 className="lw-title" id="lw-title">{campaign.title}</h2>
            {campaign.subtitle && <p className="lw-sub lw-headsub">{campaign.subtitle}</p>}
            {showMine && (
              <button className="lw-mine" type="button" onClick={() => setPhase("coupons")}>
                Your coupons <b>{state.coupons.length}</b> <span aria-hidden="true">›</span>
              </button>
            )}
          </div>
          <button
            className="lw-iconbtn lw-sound"
            type="button"
            aria-pressed={sound}
            aria-label="Sound and vibration"
            onClick={() => {
              soundRef.current = !soundRef.current;
              setSound(soundRef.current);
              if (soundRef.current) tickSound(0.5); // also unlocks audio on iPhone (needs a tap)
            }}
          >
            {sound ? ico.soundOn : ico.soundOff}
          </button>
          <button className="lw-iconbtn lw-close" type="button" aria-label="Close" onClick={() => phaseRef.current !== "spinning" && close()}>{ico.close}</button>
        </div>
        {phase !== "closed" && <ThemeDecoration decoration={decoration} />}
        <div className="lw-body">
          {phase !== "closed" && <ThemeEffect effect={themeFx} accent={themeAccent} reduced={reducedMotion} />}
          <div className="lw-cols">
            {isArc ? (
              <div className="lw-arcwrap">
                {stage}
                <div className="lw-arcfade" />
              </div>
            ) : (
              stage
            )}
            <div className="lw-side">
              {(phase === "open" || phase === "spinning" || phase === "closed") && (
                <div className="lw-pre">
                  {needPhoneFirst && (
                    <>
                      <p className="lw-sub" style={{ marginTop: 2 }}>Add your phone number to spin. Your coupon works only with this number at checkout.</p>
                      {phoneField("Phone number")}
                    </>
                  )}
                  {statusEl}
                  {((isArc && !swipeOnlyMobile) || needPhoneFirst) && (
                    <div className="lw-actions">
                      <button className="lw-btn lw-btn-dark lw-spinbtn" type="button" disabled={phase !== "open"} onClick={() => void spin(1.4)}>Spin</button>
                    </div>
                  )}
                  {terms && <p className="lw-terms">{terms}</p>}
                  {spinsLeft}
                </div>
              )}

              {(phase === "won" || phase === "code") && result && (
                <div className="lw-result" aria-live="polite">
                  <div className="lw-ticket">
                    <div className="lw-mono lw-won-eyebrow">You won</div>
                    <div className="lw-prize">{result.title}</div>
                    {phase === "won" ? (
                      <>
                        <p className="lw-sub" style={{ marginTop: 2 }}>
                          {campaign.phone === "optional"
                            ? "Add your phone number to keep the code safe. It then works only with this number at checkout."
                            : "Add your phone number to get the code. It only works with this number at checkout."}
                        </p>
                        {phoneField("Phone number")}
                        <div className="lw-actions">
                          <button className="lw-btn lw-btn-dark" type="button" disabled={busy} onClick={() => void claim(result.spin)}>
                            {busy ? "One moment…" : "Get my code"}
                          </button>
                          {campaign.phone === "optional" && (
                            <button className="lw-link" type="button" onClick={() => void claim(result.spin, true)}>Skip, show the code</button>
                          )}
                        </div>
                        <p className="lw-help">Signed in? We use your account and skip this step.</p>
                      </>
                    ) : (
                      <>
                        <CodeBox code={result.code ?? ""} />
                        <p className="lw-left">{timeLeft(result.expires, now)}</p>
                        <div className="lw-saved">{ico.check}<span>Saved to this device. Tap Shop with my coupon and we add it to your bag{result.min ? ` once it reaches ৳${result.min.toLocaleString("en-IN")}` : ""}.</span></div>
                        <div className="lw-actions">
                          <button className="lw-btn lw-btn-dark" type="button" onClick={() => shop(result.code)}>{ico.bag}Shop with my coupon</button>
                          {state.left > 0 && (
                            <button className="lw-btn lw-btn-soft" type="button" onClick={again}>Spin again</button>
                          )}
                        </div>
                      </>
                    )}
                  </div>
                  <p className="lw-terms">{minText} · One use · Not with other coupons</p>
                  {spinsLeft}
                </div>
              )}

              {phase === "lost" && (
                <div className="lw-result" aria-live="polite">
                  <div className="lw-ticket">
                    <div className="lw-mono">So close</div>
                    <div className="lw-prize">{state.left > 0 ? "Try again" : "Not this time"}</div>
                    <p className="lw-sub">{state.left > 0 ? (state.left === 1 ? "You get one more spin." : `You have ${state.left} more spins.`) : "Thanks for playing. New pieces land every week."}</p>
                    <div className="lw-actions">
                      <button className="lw-btn lw-btn-dark" type="button" onClick={again}>{state.left > 0 ? "Spin again" : "Keep shopping"}</button>
                    </div>
                  </div>
                  {spinsLeft}
                </div>
              )}

              {phase === "coupons" && (
                <div className="lw-result" aria-live="polite">
                  <button className="lw-link lw-back" type="button" onClick={backFromCoupons}>‹ Back to the wheel</button>
                  {couponTickets(state.coupons)}
                  {!state.coupons.length && <p className="lw-sub">No coupons yet. Spin the wheel to win one.</p>}
                  <p className="lw-terms">One coupon per order. Not with other coupons.</p>
                </div>
              )}

              {phase === "used" && (
                <div className="lw-result" aria-live="polite">
                  <div className="lw-ticket">
                    <div className="lw-mono">Come back tomorrow</div>
                    <div className="lw-prize lw-prize-sm">Oops! You&rsquo;re out of spins for today.</div>
                    {!state.coupons.length && !state.pending.length && <p className="lw-sub">New spins every day. New pieces land every week.</p>}
                  </div>
                  {state.pending.map((p) => (
                    <div className="lw-ticket" key={p.spin}>
                      <div className="lw-mono lw-won-eyebrow">You won</div>
                      <div className="lw-prize lw-prize-sm">{p.title}</div>
                      <div className="lw-actions">
                        <button
                          className="lw-btn lw-btn-dark"
                          type="button"
                          onClick={() => {
                            setResult({ spin: p.spin, title: p.title, retry: false, needPhone: true });
                            setPhase("won");
                          }}
                        >
                          Get my code
                        </button>
                      </div>
                    </div>
                  ))}
                  {couponTickets(state.coupons)}
                </div>
              )}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}

export default Wheel;
