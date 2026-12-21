import { useCallback, useSyncExternalStore } from "react";
import { usePage } from "@inertiajs/react";
import type { PageProps } from "@/Components/DashboardLayout";
import type { WhatsNewSummary } from "@/Types/whats-new";

/**
 * The What's New summary (sidebar count + nav badges) as every surface should
 * read it. Seeded from the shared `whatsNew` Inertia prop; a mutation on the
 * What's New page publishes the server's fresh summary here so the sidebar
 * count drops at once, without an Inertia reload. A patch only applies to the
 * props object it was made against, so the next navigation's fresh props win.
 */
type Patch = Pick<WhatsNewSummary, "unseenCount" | "navBadges" | "banner">;

let local: { base: WhatsNewSummary; patch: Patch } | null = null;
/** The newest server summary any consumer has rendered with. */
let latestBase: WhatsNewSummary | null = null;
const listeners = new Set<() => void>();

function subscribe(listener: () => void) {
    listeners.add(listener);
    return () => {
        listeners.delete(listener);
    };
}

function snapshot() {
    return local;
}

export function useWhatsNewSummary(): WhatsNewSummary | null {
    const { props } = usePage<PageProps>();
    const fromServer = props.whatsNew ?? null;
    if (fromServer) latestBase = fromServer;
    const current = useSyncExternalStore(subscribe, snapshot, snapshot);

    if (!fromServer) return null;
    return current && current.base === fromServer
        ? { ...fromServer, ...current.patch }
        : fromServer;
}

/** Returns a function that applies a summary from a mutation response. */
export function usePublishWhatsNewSummary(): (summary: Patch) => void {
    const { props } = usePage<PageProps>();
    const fromServer = props.whatsNew ?? null;
    if (fromServer) latestBase = fromServer;

    return useCallback(
        (summary: Patch) => {
            // A late response from a page the user has left must not replace
            // the patch made against the current page's props.
            if (!fromServer || fromServer !== latestBase) return;
            local = {
                base: fromServer,
                patch: {
                    unseenCount: summary.unseenCount,
                    navBadges: summary.navBadges,
                    banner: summary.banner,
                },
            };
            listeners.forEach((listener) => listener());
        },
        [fromServer],
    );
}
