import { useCallback, useEffect, useRef, useState } from "react";
import axios from "axios";
import { usePage } from "@inertiajs/react";
import type { PageProps } from "@/Components/DashboardLayout";

const LOCAL_SEEN_KEY_PREFIX = "product-tour-seen:";

/** Query param What's New uses to start a tour on its page (`?tour=<tourId>`). */
export const TOUR_QUERY_PARAM = "tour";

function requestedViaUrl(tourId: string): boolean {
    if (typeof window === "undefined") return false;
    return new URLSearchParams(window.location.search).get(TOUR_QUERY_PARAM) === tourId;
}

/**
 * Drop `?tour=` once the tour has started so a refresh, a shared link or the
 * back button doesn't start it again. Keeps Inertia's history state.
 */
function stripTourParam(): void {
    try {
        const url = new URL(window.location.href);
        if (!url.searchParams.has(TOUR_QUERY_PARAM)) return;
        url.searchParams.delete(TOUR_QUERY_PARAM);
        window.history.replaceState(window.history.state, "", url.toString());
    } catch {
        // URL/history unavailable — the tour still runs.
    }
}

// ponytail: the "seen" POST below is fire-and-forget, and Inertia remounts the
// page (and this hook) on every navigation — so dismissing a tour and quickly
// opening another record can outrace the write, re-showing the tour. localStorage
// is synchronous and survives the remount, so it closes that window; the server
// POST remains the cross-device source of truth.
function hasSeenLocally(tourId: string): boolean {
    try {
        return localStorage.getItem(LOCAL_SEEN_KEY_PREFIX + tourId) === "1";
    } catch {
        return false;
    }
}

function markSeenLocally(tourId: string): void {
    try {
        localStorage.setItem(LOCAL_SEEN_KEY_PREFIX + tourId, "1");
    } catch {
        // storage disabled (private browsing, quota) — server POST still fires
    }
}

/**
 * Step-index state machine for a ProductTour. Seen-state is read from the
 * `auth.user.seen_product_tours` Inertia prop (server-side, cross-device —
 * see HandleInertiaRequests::getUserWithLeadAgentId) so the tour auto-shows
 * once per user, not once per browser.
 *
 * `?tour=<tourId>` in the URL (What's New → Start guided tour) starts the tour
 * even if it was seen before, then the param is removed from the URL.
 */
export default function useProductTour(tourId: string, stepsCount: number) {
    const { props } = usePage<PageProps>();
    const seenTours = props.auth?.user?.seen_product_tours ?? [];

    const [requested] = useState(() => requestedViaUrl(tourId));
    const [active, setActive] = useState(
        () =>
            stepsCount > 0 &&
            (requested ||
                (!seenTours.includes(tourId) && !hasSeenLocally(tourId))),
    );
    const [stepIndex, setStepIndex] = useState(0);
    const startedFromUrl = useRef(false);

    // Keep ?tour= until the tour can start: a page whose steps are built after
    // mount (empty on the first render) still starts it once they arrive.
    useEffect(() => {
        if (!requested || startedFromUrl.current || stepsCount === 0) return;
        startedFromUrl.current = true;
        setStepIndex(0);
        setActive(true);
        stripTourParam();
    }, [requested, stepsCount]);

    // Fired once per completion/skip — never per step, never on restart.
    const dismiss = useCallback(() => {
        setActive(false);
        setStepIndex(0);
        markSeenLocally(tourId);
        axios
            .post(route("product-tours.seen", tourId), null, {
                headers: { Accept: "application/json" },
            })
            .catch(() => undefined);
    }, [tourId]);

    const restart = useCallback(() => {
        setStepIndex(0);
        setActive(true);
    }, []);

    const next = useCallback(() => {
        setStepIndex((i) => {
            if (i + 1 >= stepsCount) {
                dismiss();
                return i;
            }
            return i + 1;
        });
    }, [stepsCount, dismiss]);

    const prev = useCallback(() => {
        setStepIndex((i) => Math.max(0, i - 1));
    }, []);

    return { active, stepIndex, next, prev, skip: dismiss, restart };
}
