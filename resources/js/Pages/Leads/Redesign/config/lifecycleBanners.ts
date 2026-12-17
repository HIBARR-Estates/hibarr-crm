import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import type { LeadBannerMode, LeadMissionCtaAction } from "../types";

/**
 * Maps seeded `lead_lifecycle_statuses.key` values onto banner modes.
 * Unknown/tenant-custom keys fall through to `qualify_start`.
 *
 * Labels are English source strings — wrap in `td()` at the render site.
 */
export const LIFECYCLE_BANNER_MODE: Record<string, LeadBannerMode> = {
    new: "qualify_start",
    contacted: "qualify_start",
    not_reached: "qualify_start",
    callback: "qualify_start",
    qualifying: "qualify_resume",
    qualified: "qualified",
    nurturing: "nurture",
    converted: "converted",
    lost: "closed",
    not_fit: "closed",
};

export const LIFECYCLE_STATUS_TONE: Record<string, string> = {
    new: "blue",
    contacted: "pink",
    not_reached: "gray",
    callback: "orange",
    qualified: "green",
    nurturing: "purple",
    converted: "teal",
    lost: "black",
    qualifying: "amber",
    not_fit: "red",
};

export interface LifecycleBannerConfig {
    mode: LeadBannerMode;
    primaryCta: { label: string; action: LeadMissionCtaAction };
    secondaryCta?: { label: string; action: LeadMissionCtaAction };
}

export const LIFECYCLE_BANNER_CONFIG: Record<LeadBannerMode, LifecycleBannerConfig> = {
    qualify_start: {
        mode: "qualify_start",
        primaryCta: { label: "Start qualification", action: "qualify_start" },
    },
    qualify_resume: {
        mode: "qualify_resume",
        primaryCta: { label: "Resume qualification", action: "qualify_resume" },
    },
    qualified: {
        mode: "qualified",
        primaryCta: { label: "Create deal", action: "create_deal" },
        secondaryCta: { label: "view answers", action: "view_answers" },
    },
    converted: {
        mode: "converted",
        primaryCta: { label: "Open deal", action: "open_deal" },
        secondaryCta: { label: "Create another deal", action: "create_deal" },
    },
    nurture: {
        mode: "nurture",
        primaryCta: { label: "Start qualification", action: "qualify_start" },
    },
    closed: {
        mode: "closed",
        primaryCta: { label: "Reactivate", action: "reactivate" },
        secondaryCta: { label: "view answers", action: "view_answers" },
    },
};

/**
 * Solid / soft / mid colours of each lifecycle status tone (the same tones the status pills use). The status
 * strip fills the current step with `solid`, fades finished steps with `soft`, and tints the next-best-step bar
 * with `soft` and `mid`.
 */
export const LIFECYCLE_TONE_COLORS: Record<
    string,
    { solid: string; soft: string; mid: string }
> = {
    blue: { solid: T.BLUE, soft: T.BLUE_LIGHT, mid: T.BLUE_MID },
    pink: { solid: T.PINK, soft: T.PINK_SOFT, mid: T.PINK_MID },
    amber: { solid: T.AMBER_TEXT, soft: T.AMBER_SOFT, mid: T.AMBER_MID },
    green: { solid: T.GREEN, soft: T.GREEN_LIGHT, mid: T.GREEN_MID },
    teal: { solid: T.TEAL, soft: T.TEAL_SOFT, mid: T.TEAL_MID },
    gray: { solid: T.TEXT_MUTED, soft: T.SURFACE_2, mid: T.BORDER },
    orange: { solid: T.ORANGE, soft: T.AMBER_SOFT, mid: T.ORANGE_MID },
    purple: { solid: T.PURPLE, soft: T.PURPLE_SOFT, mid: T.PURPLE_MID },
    black: { solid: T.TEXT, soft: T.SURFACE_2, mid: T.BORDER },
    red: { solid: T.RED, soft: T.RED_SOFT, mid: T.RED_MID },
};

export function lifecycleToneColors(statusKey: string) {
    return (
        LIFECYCLE_TONE_COLORS[LIFECYCLE_STATUS_TONE[statusKey] ?? "gray"] ??
        LIFECYCLE_TONE_COLORS.gray
    );
}

/** The path a lead normally follows; every other status sits behind "Other" on the strip. */
export const LIFECYCLE_PATH_KEYS = [
    "new",
    "contacted",
    "qualifying",
    "qualified",
    "converted",
] as const;

export const LIFECYCLE_PATH_ICONS: Record<string, string> = {
    new: "plus",
    contacted: "phone",
    qualifying: "list",
    qualified: "award",
    converted: "briefcase",
};
