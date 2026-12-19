import { useCallback, useEffect, useRef, useState } from "react";
import axios from "axios";
import { usePublishWhatsNewSummary } from "@/Components/WhatsNew/whatsNewSummary";
import type { WhatsNewEntry, WhatsNewSummary } from "@/Types/whats-new";

export interface WhatsNewEntryState extends WhatsNewEntry {
    /**
     * Whether the entry was new when the page loaded. Sections are built from
     * this, so opening an entry clears its New chip without moving it out of
     * "New for you" under the user's cursor.
     */
    newOnLoad: boolean;
}

type SummaryPatch = Pick<WhatsNewSummary, "unseenCount" | "navBadges" | "banner">;

/** Tracking must never hold up reading an entry or starting its tour for long. */
const TRACKING_TIMEOUT_MS = 5000;

interface InteractionResponse {
    status: string;
    summary?: SummaryPatch;
}

/**
 * Local source of truth for the page's entries, seeded from the deferred
 * `entries` prop. Opening an entry or starting its tour posts once and patches
 * this state plus the sidebar summary from the response — no Inertia reload.
 */
export default function useWhatsNewEntries(initial: WhatsNewEntry[] | undefined) {
    const publishSummary = usePublishWhatsNewSummary();
    const [entries, setEntries] = useState<WhatsNewEntryState[] | null>(() =>
        initial ? initial.map((e) => ({ ...e, newOnLoad: e.isNew })) : null,
    );

    // The deferred prop arrives after first paint.
    useEffect(() => {
        if (initial && entries === null) {
            setEntries(initial.map((e) => ({ ...e, newOnLoad: e.isNew })));
        }
    }, [initial, entries]);

    const patch = useCallback((slug: string, changes: Partial<WhatsNewEntryState>) => {
        setEntries((current) =>
            current
                ? current.map((e) => (e.slug === slug ? { ...e, ...changes } : e))
                : current,
        );
    }, []);

    /** Resolves true when the server recorded it. Bounded, and never throws. */
    const post = useCallback(
        async (routeName: string, slug: string): Promise<boolean> => {
            try {
                const { data } = await axios.post<InteractionResponse>(
                    route(routeName, slug),
                    null,
                    { headers: { Accept: "application/json" }, timeout: TRACKING_TIMEOUT_MS },
                );
                if (data?.summary) publishSummary(data.summary);
                return true;
            } catch {
                // Tracking only — never block reading the entry or starting a tour.
                return false;
            }
        },
        [publishSummary],
    );

    const openingSlugs = useRef(new Set<string>());

    // The New chip clears at once; `opened` is set only when the server
    // confirms, so a failed request is tried again the next time it's opened.
    const markOpened = useCallback(
        (entry: WhatsNewEntryState) => {
            if (entry.opened || openingSlugs.current.has(entry.slug)) return;
            openingSlugs.current.add(entry.slug);
            patch(entry.slug, { isNew: false });
            void post("whats-new.opened", entry.slug).then((saved) => {
                openingSlugs.current.delete(entry.slug);
                if (saved) patch(entry.slug, { opened: true });
            });
        },
        [patch, post],
    );

    const markTourStarted = useCallback(
        async (entry: WhatsNewEntryState) => {
            patch(entry.slug, { isNew: false });
            await post("whats-new.tour-started", entry.slug);
        },
        [patch, post],
    );

    return { entries, markOpened, markTourStarted };
}
