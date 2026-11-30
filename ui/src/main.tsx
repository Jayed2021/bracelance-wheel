import { createRoot } from "react-dom/client";
import type { WheelConfig } from "./wheel-types";
import { WheelLauncher } from "./WheelLauncher";
import "./bracelance.css";
import "./wheel.css";

/**
 * Bracelance Wheel popup. Loaded by the plugin's small loader (frontend.php) only
 * when a campaign is running, or for a preview/reset link. The loader leaves the
 * campaign it fetched in window.__bwPrefetched so we don't ask twice.
 */
declare global {
  interface Window {
    __bwPrefetched?: WheelConfig | null;
    __bwMounted?: boolean;
  }
}

function mount() {
  if (window.__bwMounted) return;
  window.__bwMounted = true;
  const el = document.createElement("div");
  el.id = "bracelance-wheel";
  document.body.appendChild(el);
  createRoot(el).render(<WheelLauncher prefetched={window.__bwPrefetched ?? null} />);
}

if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", mount);
else mount();
