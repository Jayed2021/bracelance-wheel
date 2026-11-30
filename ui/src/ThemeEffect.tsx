
import { useEffect, useMemo, useState } from "react";
import type { EffectId } from "./wheel-themes";

/**
 * Theme light effects (step 2): a CSS-only particle layer — no per-frame JS,
 * no canvas, a handful of absolutely-positioned divs with randomised inline
 * styles and a shared CSS @keyframes animation (ported from the design
 * artifact's `fx()`). Callers only mount this while the wheel is open, so it
 * adds nothing to page weight while the wheel is closed.
 *
 * - Renders nothing when `reduced` (prefers-reduced-motion) is true.
 * - Pauses (not unmounts) when the tab is hidden, via a CSS class.
 * - Fixed small particle count (12), one layer, pure CSS transforms/opacity —
 *   this is what keeps it light on low-end Android, not device detection.
 */
const COUNT = 12;

type Particle = { style: React.CSSProperties; cls: string };

function rand(min: number, max: number): number {
  return min + Math.random() * (max - min);
}

function buildParticles(effect: EffectId, accent: string): Particle[] {
  if (effect === "none") return [];
  return Array.from({ length: COUNT }, (): Particle => {
    switch (effect) {
      case "snow":
        return {
          cls: "lw-fx-p",
          style: {
            left: `${rand(0, 100)}%`,
            width: rand(4, 8),
            height: rand(4, 8),
            borderRadius: "999px",
            background: "#fff",
            opacity: rand(0.5, 1),
            animationDuration: `${rand(5, 10)}s`,
            animationDelay: `${-rand(0, 8)}s`,
          },
        };
      case "lanterns":
        return {
          cls: "lw-fx-g",
          style: {
            left: `${rand(5, 95)}%`,
            top: `${rand(0, 70)}%`,
            width: rand(3, 6),
            height: rand(3, 6),
            borderRadius: "999px",
            background: accent,
            boxShadow: `0 0 6px ${accent}`,
            animationDuration: `${rand(2, 4)}s`,
            animationDelay: `${-rand(0, 3)}s`,
          },
        };
      case "confetti":
        return {
          cls: "lw-fx-p",
          style: {
            left: `${rand(0, 100)}%`,
            width: 5,
            height: 8,
            background: Math.random() > 0.5 ? accent : "#fff",
            opacity: 0.85,
            ["--rot" as string]: Math.random() > 0.5 ? "360deg" : "-360deg",
            animationDuration: `${rand(3, 6)}s`,
            animationDelay: `${-rand(0, 5)}s`,
          },
        };
      case "petals":
        return {
          cls: "lw-fx-p",
          style: {
            left: `${rand(0, 100)}%`,
            width: 8,
            height: 6,
            borderRadius: "50% 10%",
            background: accent,
            opacity: 0.8,
            ["--rot" as string]: Math.random() > 0.5 ? "180deg" : "-180deg",
            animationDuration: `${rand(5, 9)}s`,
            animationDelay: `${-rand(0, 7)}s`,
          },
        };
      case "leaves":
        return {
          cls: "lw-fx-p",
          style: {
            left: `${rand(0, 100)}%`,
            width: 9,
            height: 7,
            borderRadius: "40% 10%",
            background: accent,
            opacity: 0.8,
            ["--rot" as string]: Math.random() > 0.5 ? "300deg" : "-300deg",
            animationDuration: `${rand(6, 10)}s`,
            animationDelay: `${-rand(0, 8)}s`,
          },
        };
      case "rain":
        return {
          cls: "lw-fx-p",
          style: {
            left: `${rand(0, 100)}%`,
            width: 1.6,
            height: rand(14, 24),
            background: accent,
            opacity: 0.55,
            animationDuration: `${rand(0.8, 1.4)}s`,
            animationDelay: `${-rand(0, 1.4)}s`,
          },
        };
      case "sparkles":
      default:
        return {
          cls: "lw-fx-s",
          style: {
            left: `${rand(0, 100)}%`,
            top: `${rand(0, 100)}%`,
            width: rand(2, 4),
            height: rand(2, 4),
            borderRadius: "999px",
            background: accent,
            animationDuration: `${rand(1, 2.5)}s`,
            animationDelay: `${-rand(0, 2)}s`,
          },
        };
    }
  });
}

export function ThemeEffect({ effect, accent, reduced }: { effect: EffectId; accent: string; reduced: boolean }) {
  const [hidden, setHidden] = useState(false);

  useEffect(() => {
    const onVis = () => setHidden(document.hidden);
    onVis();
    document.addEventListener("visibilitychange", onVis);
    return () => document.removeEventListener("visibilitychange", onVis);
  }, []);

  // Stable per-mount randomisation (regenerating every render would restart the fall).
  const particles = useMemo(() => buildParticles(effect, accent), [effect, accent]);

  if (reduced || effect === "none" || particles.length === 0) return null;

  return (
    <div className={`lw-fx-layer${hidden ? " lw-fx-paused" : ""}`} aria-hidden="true">
      {particles.map((p, i) => (
        <div key={i} className={p.cls} style={p.style} />
      ))}
    </div>
  );
}

export default ThemeEffect;
