import type { LeadShowProps } from "../Show";
import {
    REDESIGN_FONT_STACK,
    REDESIGN_TOKENS,
} from "@/Components/Redesign";

export const LEAD_REDESIGN_TOKENS = REDESIGN_TOKENS;
export const LEAD_REDESIGN_FONT_STACK = REDESIGN_FONT_STACK;

/** Record tabs — same order as Deals, plus lead-only deals/marketing. */
export type LeadRecordTab =
    | "overview"
    | "notes"
    | "tasks"
    | "meetings"
    | "calls"
    | "files"
    | "deals"
    | "exposes"
    | "itinerary"
    | "sally"
    | "marketing"
    | "qualification"
    | "financials";

/** Meta tabs — match Deals' dealinfo/timeline split (past the divider). */
export type LeadMetaTab = "leadinfo" | "timeline";

export type WorkspaceTabId = LeadRecordTab | LeadMetaTab;

/** Built-in Lead info sections (native lead fields). */
export type LeadInfoCoreSectionId = "personal" | "address";

/** Lead-info sidebar section — core panels + custom-field categories. */
export type LeadInfoSectionId =
    | LeadInfoCoreSectionId
    | `category-${number}`;

/** Dossier rail — glanceable overview + marketing engagement. */
export type DossierSectionId = "overview" | "engagement";

export type LeadBannerMode =
    | "qualify_start"
    | "qualify_resume"
    | "qualified"
    | "converted"
    | "nurture"
    | "closed";

export type LeadMissionCtaAction =
    | "qualify_start"
    | "qualify_resume"
    | "create_deal"
    | "open_deal"
    | "reactivate"
    | "view_answers"
    | null;

export type LeadRedesignProps = LeadShowProps;

export interface LeadTabCount {
    notes?: number;
    tasks?: number;
    meetings?: number;
    calls?: number;
    files?: number;
    deals?: number;
    exposes?: number;
    itinerary?: number;
    sally?: number;
    qualification?: number;
}

/** Last contacted on a lead (App\Services\LeadLastContactService), behind crm.lead-last-contacted. */
export interface LeadLastContact {
    /** Whole days since the last outreach, in the server's timezone (same one the rhythm cells use). */
    age_days?: number | null;
    /** Our last outreach (call placed, email or WhatsApp message sent, meeting held or rescheduled), ISO; null when never. */
    at: string | null;
    channel: "call" | "email" | "whatsapp" | "meeting" | null;
    direction: "outbound" | "inbound" | null;
    last_out_at: string | null;
    last_in_at: string | null;
    /** Their last contact is newer than our last outreach. */
    waiting_on_us: boolean;
    /** Unanswered call tries since the last real conversation. */
    tries_since: number;
    /** One entry per day, oldest first: 0 none, 1 we reached out, 2 they reached us. */
    rhythm: Array<0 | 1 | 2>;
    /** Calendar date (YYYY-MM-DD, server timezone) of the first rhythm cell. */
    rhythm_from?: string;
}
