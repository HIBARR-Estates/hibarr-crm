import { useEffect, useState } from "react";
import axios from "axios";
import {
    knownZoomAvailability,
    rememberZoomAvailability,
} from "@/Components/Redesign/meeting/meetingFormUtils";

/** Hardcoded so a missing Ziggy name cannot break the meeting form. */
const ZOOM_AVAILABILITY_URL = (userId: number) =>
    `/account/meetings/zoom-availability/${userId}`;

const inflight = new Map<number, Promise<boolean | null>>();

function fetchZoomAvailability(userId: number): Promise<boolean | null> {
    const pending = inflight.get(userId);
    if (pending) return pending;

    const request = axios
        .get<{ canAutoCreate?: boolean | null }>(ZOOM_AVAILABILITY_URL(userId))
        .then(({ data }) =>
            typeof data?.canAutoCreate === "boolean" ? data.canAutoCreate : null,
        )
        .catch(() => null)
        .then((canAutoCreate) => {
            rememberZoomAvailability(userId, canAutoCreate);
            inflight.delete(userId);
            return canAutoCreate;
        });
    inflight.set(userId, request);
    return request;
}

export type ZoomAvailability = "unknown" | "loading" | "connected" | "not-connected";

/**
 * Can OL create the Zoom meeting for this organizer? Asked once per user per
 * page load, only while `enabled` (Zoom picked and calendar sync on).
 */
export default function useZoomAvailability(
    organizerId: number | null | undefined,
    enabled: boolean,
): ZoomAvailability {
    const toState = (value: boolean | null | undefined): ZoomAvailability =>
        value === undefined
            ? "loading"
            : value === null
              ? "unknown"
              : value
                ? "connected"
                : "not-connected";

    const [state, setState] = useState<ZoomAvailability>(() =>
        organizerId && enabled
            ? toState(knownZoomAvailability(organizerId))
            : "unknown",
    );

    useEffect(() => {
        if (!organizerId || !enabled) {
            setState("unknown");
            return;
        }
        const known = knownZoomAvailability(organizerId);
        setState(toState(known));
        if (known !== undefined) return;

        let cancelled = false;
        void fetchZoomAvailability(organizerId).then((value) => {
            if (!cancelled) setState(toState(value));
        });
        return () => {
            cancelled = true;
        };
    }, [organizerId, enabled]);

    return state;
}
