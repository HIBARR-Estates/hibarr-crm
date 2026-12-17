import type { Lead } from "@/Types/api/leads";
import {
    LIFECYCLE_BANNER_CONFIG,
    LIFECYCLE_BANNER_MODE,
    LIFECYCLE_STATUS_TONE,
    type LifecycleBannerConfig,
} from "../config/lifecycleBanners";
import type { LeadBannerMode } from "../types";

export interface LeadLifecycleStatusOption {
    id: number;
    key: string;
    label: string;
    label_color?: string | null;
}

export interface ResolvedLifecycle {
    statusKey: string;
    statusLabel: string;
    tone: string;
    bannerMode: LeadBannerMode;
    banner: LifecycleBannerConfig;
}

function leadStatusKey(lead: Lead): string {
    const raw =
        (lead as { lead_lifecycle_status?: { key?: string; name?: string } })
            .lead_lifecycle_status?.key ||
        (lead as { lifecycle_status?: string }).lifecycle_status ||
        (lead as { status?: string }).status ||
        "new";
    return String(raw).toLowerCase().replace(/\s+/g, "_");
}

/**
 * What the lead actually has, as opposed to what its status says. Leave a fact out when it is not known yet
 * (still loading): the banner then follows the status alone.
 */
export interface LeadLifecycleFacts {
    dealCount?: number;
    /** A qualification run is in progress and can be resumed. */
    hasActiveQualification?: boolean;
    /** At least one qualification run has saved answers. */
    hasQualificationAnswers?: boolean;
}

export function resolveLifecycle(
    lead: Lead,
    statuses?: LeadLifecycleStatusOption[] | null,
    facts: LeadLifecycleFacts = {},
): ResolvedLifecycle {
    const statusKey = leadStatusKey(lead);
    const fromList = statuses?.find(
        (s) => s.key === statusKey || String(s.id) === statusKey,
    );
    let bannerMode: LeadBannerMode =
        LIFECYCLE_BANNER_MODE[statusKey] ??
        LIFECYCLE_BANNER_MODE[fromList?.key ?? ""] ??
        "qualify_start";

    // "Qualifying" with nothing to resume: the next step is to start one.
    if (bannerMode === "qualify_resume" && facts.hasActiveQualification === false) {
        bannerMode = "qualify_start";
    }

    let banner: LifecycleBannerConfig = LIFECYCLE_BANNER_CONFIG[bannerMode];

    // "Converted" with no deal: nothing to open, so the step is to create one.
    if (bannerMode === "converted" && facts.dealCount === 0) {
        banner = {
            mode: bannerMode,
            primaryCta: { label: "Create deal", action: "create_deal" },
        };
    }

    // No saved answers: nothing to view.
    if (
        banner.secondaryCta?.action === "view_answers" &&
        facts.hasQualificationAnswers === false
    ) {
        banner = { mode: banner.mode, primaryCta: banner.primaryCta };
    }

    return {
        statusKey: fromList?.key ?? statusKey,
        statusLabel: fromList?.label ?? statusKey.replace(/_/g, " "),
        tone: LIFECYCLE_STATUS_TONE[fromList?.key ?? statusKey] ?? "gray",
        bannerMode,
        banner,
    };
}
