/** Coupon wheel types shared by the server routes and the browser (see lib/wheel.ts). */

import type { CampaignThemeId, CustomTheme } from "./wheel-themes";

/** What the wheel needs to draw a campaign (campaigns.php → public_view). */
export type WheelCampaign = {
  id: number;
  look: { game: "dial" | "arc"; button: "tab" | "pill" | "peek"; sheet: "light" | "dark"; theme: CampaignThemeId };
  /** Only present (and only meaningful) when look.theme === "custom". */
  customTheme?: CustomTheme | null;
  title: string;
  subtitle: string;
  terms: string;
  slices: { big: string; small: string; hero: boolean; retry: boolean }[];
  phone: "off" | "optional" | "before_spin" | "before_code";
  perDay: number;
  retryExtra: boolean;
  usedUp: "today" | "hide";
  /** "swipe_only" removes the tap-to-spin button on phones/tablets; desktop always keeps it. */
  mobileSpin: "both" | "swipe_only";
  show: {
    home: boolean;
    shop: boolean;
    product: boolean;
    cart: boolean;
    auto: "off" | "delay" | "exit";
    delay: number;
    views: number;
    snooze_days: number;
  };
};

export type WheelConfig = { active: boolean; preview?: boolean; trusted?: boolean; campaign?: WheelCampaign };
