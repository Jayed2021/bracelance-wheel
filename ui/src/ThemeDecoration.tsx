import type { Decoration } from "./wheel-themes";

/**
 * Theme decoration motifs (step 2). Each is a small, colour-parameterised SVG
 * ported from the approved design artifact (motif.* functions) — kept flat
 * and literal, not photoreal, so they read at 40px tall under the wheel's
 * header. `a`/`b` are the theme's two accent colours.
 */
function Motif({ id, a, b, label }: Decoration) {
  switch (id) {
    case "crescentLantern":
      return (
        <svg viewBox="0 0 120 40" width="72" height="30" aria-hidden="true">
          <path d="M30 8a12 12 0 100 24 10 10 0 010-24z" fill={a} />
          <circle cx="50" cy="12" r="1.6" fill={b} />
          <circle cx="58" cy="22" r="1.3" fill={b} />
          <circle cx="46" cy="24" r="1" fill={b} />
          <g transform="translate(78 4)">
            <line x1="6" y1="0" x2="6" y2="4" stroke={b} strokeWidth="1.2" />
            <path d="M0 4h12l-2 20a4 4 0 01-4 4h0a4 4 0 01-4-4z" fill={b} />
            <rect x="2" y="24" width="8" height="3" fill={b} />
          </g>
        </svg>
      );
    case "diyaLotus":
      return (
        <svg viewBox="0 0 120 40" width="72" height="30" aria-hidden="true">
          <path d="M30 26c-14 0-18-10-18-10s4 3 18 3 18-3 18-3-4 10-18 10z" fill={a} />
          <ellipse cx="30" cy="16" rx="3" ry="7" fill={b} />
          <g transform="translate(70 6)" fill={a}>
            <path d="M10 28c-8-2-10-10-10-14 4 2 7 6 10 10 3-4 6-8 10-10 0 4-2 12-10 14z" />
            <circle cx="10" cy="4" r="3" fill={b} />
          </g>
        </svg>
      );
    case "alpanaSun":
      return (
        <svg viewBox="0 0 120 40" width="72" height="30" aria-hidden="true">
          <circle cx="30" cy="20" r="11" fill={a} />
          {Array.from({ length: 10 }, (_, i) => {
            const ang = (i * 36 * Math.PI) / 180;
            return (
              <line
                key={i}
                x1="30"
                y1="20"
                x2={(30 + 16 * Math.cos(ang)).toFixed(1)}
                y2={(20 + 16 * Math.sin(ang)).toFixed(1)}
                stroke={a}
                strokeWidth="2"
              />
            );
          })}
          <path d="M70 28c6-10 12-10 18 0-6 4-12 4-18 0z" fill={b} />
          <path d="M70 28c6 10 12 10 18 0" fill="none" stroke={b} strokeWidth="1.4" />
        </svg>
      );
    case "rayBurstMap":
      return (
        <svg viewBox="0 0 120 40" width="72" height="30" aria-hidden="true">
          <circle cx="30" cy="20" r="9" fill={a} />
          {Array.from({ length: 12 }, (_, i) => {
            const ang = (i * 30 * Math.PI) / 180;
            return (
              <line
                key={i}
                x1="30"
                y1="20"
                x2={(30 + 15 * Math.cos(ang)).toFixed(1)}
                y2={(20 + 15 * Math.sin(ang)).toFixed(1)}
                stroke={a}
                strokeWidth="1.6"
                opacity={0.55}
              />
            );
          })}
          <path
            d="M72 10c3 2 9 1 11 5 2 3-1 5 2 8 2 2 5 0 5 4 0 4-6 6-9 9-2 2-1 5-5 5-3 0-4-3-7-4-4-1-6 2-9-1-2-2 1-5-1-8-2-2-5-1-5-5s4-4 5-7c1-3-1-6 2-8 2-2 6 1 11-2z"
            fill={b}
            opacity={0.9}
          />
        </svg>
      );
    case "heart":
      return (
        <svg viewBox="0 0 60 40" width="46" height="30" aria-hidden="true">
          <path
            d="M30 32C14 22 6 14 6 6c0-6 10-10 24 2 14-12 24-8 24-2 0 8-8 16-24 26z"
            fill="none"
            stroke={a}
            strokeWidth="2.4"
            strokeLinejoin="round"
          />
        </svg>
      );
    case "numberBurst":
      return (
        <svg viewBox="0 0 100 40" width="70" height="28" aria-hidden="true">
          <text x="50" y="27" textAnchor="middle" fontFamily="ui-monospace,monospace" fontWeight="800" fontSize="24" fill={a}>
            {label}
          </text>
          <circle cx="8" cy="8" r="2.2" fill={b} />
          <circle cx="92" cy="10" r="1.6" fill={b} />
          <circle cx="90" cy="30" r="2" fill={b} />
          <circle cx="6" cy="30" r="1.4" fill={b} />
        </svg>
      );
    case "lightningTag":
      return (
        <svg viewBox="0 0 80 40" width="54" height="27" aria-hidden="true">
          <path d="M18 4l-10 16h8l-4 16 14-18h-8z" fill={a} />
          <path d="M50 10h18l6 6-6 16H50l-6-16z" fill="none" stroke={b} strokeWidth="2" />
          <circle cx="54" cy="14" r="1.6" fill={b} />
        </svg>
      );
    case "circuit":
      return (
        <svg viewBox="0 0 100 40" width="70" height="27" aria-hidden="true">
          <path
            d="M4 20h18m0 0a6 6 0 006-6V8m-6 12a6 6 0 006 6v6m10-12h16m0 0v-8h14m0 8h18m-18 0v8h-10"
            fill="none"
            stroke={a}
            strokeWidth="1.6"
          />
          {[[22, 20], [28, 8], [28, 32], [58, 20], [72, 12], [90, 20]].map(([x, y], i) => (
            <circle key={i} cx={x} cy={y} r="2.1" fill={b} />
          ))}
        </svg>
      );
    case "sun":
      return (
        <svg viewBox="0 0 60 40" width="44" height="30" aria-hidden="true">
          <circle cx="30" cy="22" r="10" fill={a} />
          {Array.from({ length: 8 }, (_, i) => {
            const ang = (i * 45 * Math.PI) / 180;
            return (
              <line
                key={i}
                x1={(30 + 13 * Math.cos(ang)).toFixed(1)}
                y1={(22 + 13 * Math.sin(ang)).toFixed(1)}
                x2={(30 + 19 * Math.cos(ang)).toFixed(1)}
                y2={(22 + 19 * Math.sin(ang)).toFixed(1)}
                stroke={b}
                strokeWidth="2.4"
                strokeLinecap="round"
              />
            );
          })}
        </svg>
      );
    case "raindropLeaf":
      return (
        <svg viewBox="0 0 80 40" width="54" height="28" aria-hidden="true">
          <path d="M20 4c8 10 12 16 12 21a12 12 0 11-24 0c0-5 4-11 12-21z" fill={a} />
          <path d="M58 30c-14-2-18-10-18-16 8 0 14 2 18 8 4-6 10-8 18-8 0 6-4 14-18 16z" fill={b} />
        </svg>
      );
    case "leaf":
      return (
        <svg viewBox="0 0 60 40" width="44" height="28" aria-hidden="true">
          <path d="M30 4c14 4 20 14 20 22a20 20 0 01-40 0c0-8 6-18 20-22z" fill={a} />
          <path d="M30 6v30" stroke={b} strokeWidth="1.4" />
        </svg>
      );
    case "snowflake":
      return (
        <svg viewBox="0 0 50 50" width="34" height="34" aria-hidden="true">
          <g stroke={a} strokeWidth="2" strokeLinecap="round">
            {[0, 60, 120].map((r) => (
              <g key={r} transform={`rotate(${r} 25 25)`}>
                <line x1="25" y1="4" x2="25" y2="46" />
                <line x1="25" y1="10" x2="17" y2="16" />
                <line x1="25" y1="10" x2="33" y2="16" />
              </g>
            ))}
          </g>
        </svg>
      );
    case "firework":
      return (
        <svg viewBox="0 0 60 40" width="44" height="30" aria-hidden="true">
          {Array.from({ length: 10 }, (_, i) => {
            const ang = (i * 36 * Math.PI) / 180;
            return (
              <line
                key={i}
                x1="30"
                y1="18"
                x2={(30 + 16 * Math.cos(ang)).toFixed(1)}
                y2={(18 + 16 * Math.sin(ang)).toFixed(1)}
                stroke={i % 2 ? a : b}
                strokeWidth="2"
                strokeLinecap="round"
              />
            );
          })}
          <circle cx="30" cy="18" r="2.4" fill={a} />
        </svg>
      );
    case "bouquet":
      return (
        <svg viewBox="0 0 60 40" width="44" height="28" aria-hidden="true">
          <g fill={a}>
            <circle cx="18" cy="14" r="6" />
            <circle cx="30" cy="10" r="6" />
            <circle cx="42" cy="15" r="6" />
          </g>
          <path d="M30 20v16" stroke={b} strokeWidth="2" />
          <path d="M18 20l-4 14M42 21l4 14" stroke={b} strokeWidth="1.6" />
        </svg>
      );
    case "necktie":
      return (
        <svg viewBox="0 0 40 40" width="26" height="28" aria-hidden="true">
          <path d="M14 4h12l-2 8-4 4-4-4z" fill={b} />
          <path d="M16 16h8l6 14-10 8-10-8z" fill={a} />
        </svg>
      );
    case "pencilBook":
      return (
        <svg viewBox="0 0 80 40" width="54" height="27" aria-hidden="true">
          <rect x="6" y="20" width="30" height="14" rx="1.5" fill={a} />
          <rect x="6" y="20" width="30" height="3" fill={b} />
          <g transform="translate(46 4) rotate(45)">
            <rect x="0" y="0" width="7" height="26" fill={b} />
            <polygon points="0,26 7,26 3.5,34" fill="#caa44a" />
          </g>
        </svg>
      );
    case "glassesConfetti":
      return (
        <svg viewBox="0 0 80 40" width="54" height="27" aria-hidden="true">
          <g fill="none" stroke={a} strokeWidth="2.4">
            <circle cx="18" cy="22" r="10" />
            <circle cx="46" cy="22" r="10" />
            <line x1="28" y1="20" x2="36" y2="20" />
            <line x1="8" y1="20" x2="2" y2="16" />
            <line x1="56" y1="20" x2="62" y2="16" />
          </g>
          <rect x="66" y="6" width="4" height="4" fill={b} />
          <rect x="74" y="16" width="4" height="4" fill={a} />
          <rect x="60" y="24" width="4" height="4" fill={b} />
        </svg>
      );
    case "marigoldLeaf":
      // A marigold flower (a ring of overlapping petal circles around a centre) + a leaf.
      return (
        <svg viewBox="0 0 90 40" width="60" height="28" aria-hidden="true">
          <g>
            {Array.from({ length: 8 }, (_, i) => {
              const ang = (i * 45 * Math.PI) / 180;
              return <circle key={i} cx={(20 + 7 * Math.cos(ang)).toFixed(1)} cy={(18 + 7 * Math.sin(ang)).toFixed(1)} r="5" fill={b} opacity={0.9} />;
            })}
            <circle cx="20" cy="18" r="5.5" fill={a} />
          </g>
          <path d="M52 30c-10-2-13-9-13-14 6 0 11 2 13 7 2-5 7-7 13-7 0 5-3 12-13 14z" fill={b} />
        </svg>
      );
    case "lightsGift":
      // A string of light bulbs on a swagged line + a plain ribboned gift box. No nativity imagery.
      return (
        <svg viewBox="0 0 110 40" width="70" height="26" aria-hidden="true">
          <path d="M4 8c8 10 18 10 26 0s18-10 26 0 18 10 26 0" fill="none" stroke={b} strokeWidth="1.2" opacity={0.6} />
          {[4, 17, 30, 43, 56, 69, 82].map((x, i) => (
            <circle key={i} cx={x + 13} cy={i % 2 === 0 ? 10 : 6} r="2.4" fill={i % 2 === 0 ? a : b} />
          ))}
          <g transform="translate(78 16)">
            <rect x="0" y="6" width="24" height="18" fill={a} />
            <rect x="0" y="6" width="24" height="4" fill={b} />
            <rect x="10" y="0" width="4" height="24" fill={b} />
          </g>
        </svg>
      );
    case "none":
    default:
      return null;
  }
}

export function ThemeDecoration({ decoration }: { decoration: Decoration | null }) {
  if (!decoration) return null;
  return (
    <div className="lw-decoration">
      <Motif {...decoration} />
    </div>
  );
}

export default ThemeDecoration;
