/** Shared on every page as `whatsNew` (HandleInertiaRequests::getWhatsNew). */
export interface WhatsNewSummary {
    url: string;
    /** Entries that are new for this user and not opened yet. */
    unseenCount: number;
    /** Sidebar item keys whose "New" badge is still live (ends on a set date for everyone). */
    navBadges: string[];
    /**
     * The entry the top-of-page banner announces: the newest one that is new for
     * this user and whose banner they have not closed. Null when there is none or
     * crm.whats-new-banner is off. Absent when the summary fell back (error).
     */
    banner?: WhatsNewBanner | null;
}

/** The banner's entry. Title and summary are lang keys by slug (whats_new.entries.<slug>.*). */
export interface WhatsNewBanner {
    slug: string;
    kind: WhatsNewKind;
    category: string;
    /** Other entries that are also new for this user. */
    moreCount: number;
}

export type WhatsNewKind = "new" | "improved";

/** One entry as sent to the What's New page (WhatsNewService::entriesFor). Copy is lang keys by slug. */
export interface WhatsNewEntry {
    id: number;
    slug: string;
    category: string;
    kind: WhatsNewKind;
    /** Null when there is no tour or it isn't available to this user. */
    tourId: string | null;
    targetUrl: string | null;
    navKey: string | null;
    publishedAt: string;
    guideSteps: number;
    isHighlighted: boolean;
    isNew: boolean;
    opened: boolean;
}

/** A guided tour from tour-registry.json the user may start (TourRegistry::availableFor). */
export interface WhatsNewTour {
    id: string;
    launch: "url" | "record";
    url: string | null;
    record: "deal" | "lead" | null;
    category: string;
}
