import { useCallback, useState } from "react";
import axios from "axios";
import { router } from "@inertiajs/react";
import { TOUR_QUERY_PARAM } from "@/Components/ProductTour/useProductTour";
import type { WhatsNewTour } from "@/Types/whats-new";

export interface TourLaunchFailure {
    id: string;
    /** no_target: a record tour with no deal/lead to open yet. */
    reason: "no_target" | "error";
}

export function withTourParam(url: string, tourId: string): string {
    const [path, hash = ""] = url.split("#");
    const separator = path.includes("?") ? "&" : "?";
    return `${path}${separator}${TOUR_QUERY_PARAM}=${encodeURIComponent(tourId)}${hash ? `#${hash}` : ""}`;
}

/**
 * Starts a guided tour from What's New: visits the tour's page with
 * `?tour=<id>`, which useProductTour picks up. Record tours (deal/lead page)
 * first ask the server for the user's most recently updated record.
 * `beforeVisit` (recording the tour as started) runs only after a page to run
 * the tour on has been found.
 */
export default function useLaunchTour() {
    const [launchingId, setLaunchingId] = useState<string | null>(null);
    const [failure, setFailure] = useState<TourLaunchFailure | null>(null);

    const launch = useCallback(
        async (tour: WhatsNewTour, beforeVisit?: () => Promise<void>) => {
            setLaunchingId(tour.id);
            setFailure(null);

            try {
                let url = tour.launch === "url" ? tour.url : null;
                if (tour.launch === "record") {
                    const { data } = await axios.get<{ url?: string }>(
                        route("whats-new.tour-target", tour.id),
                        { headers: { Accept: "application/json" } },
                    );
                    url = data?.url ?? null;
                }

                if (!url) throw new Error("No page to run the tour on");

                // Record the tour as started only once there is a page to run it
                // on, so a deal/lead tour with no record doesn't clear the entry.
                if (beforeVisit) await beforeVisit();

                router.visit(withTourParam(url, tour.id), {
                    onFinish: () => setLaunchingId(null),
                });
            } catch (error) {
                setLaunchingId(null);
                const notFound =
                    axios.isAxiosError(error) && error.response?.status === 404;
                setFailure({ id: tour.id, reason: notFound ? "no_target" : "error" });
            }
        },
        [],
    );

    return { launch, launchingId, failure };
}
