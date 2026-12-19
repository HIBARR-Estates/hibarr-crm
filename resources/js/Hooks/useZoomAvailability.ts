import { useEffect, useState } from "react";
import axios from "axios";
import {
    forgetZoomAvailability,
    knownZoomAvailability,
    rememberZoomAvailability,
    ZOOM_AVAILABILITY_EVENT,
} from "@/Components/Redesign/meeting/meetingFormUtils";

/** Hardcoded so a missing Ziggy name cannot break the meeting form. */
const ZOOM_AVAILABILITY_URL = (userId: number) =>
    `/account/meetings/zoom-availability/${userId}`;

const inflight = new Map<number, Promise<boolean | null>>();

function fetchZoomAvailability(
    userId: number,
    fresh: boolean,
): Promise<boolean | null> {
    const pending = inflight.get(userId);
    if (pending) return pending;

    const request = axios
        .get<{ canAutoCreate?: boolean | null }>(ZOOM_AVAILABILITY_URL(userId), {
            // After the tab regains focus: skip the server's cached answer.
            params: fresh ? { fresh: 1 } : undefined,
        })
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
 * Re-render whenever a Zoom availability answer arrives, so a parent that
 * validates with isZoomAutoCreateEnabled() (e.g. a submit button) sees it.
 */
export function useZoomAvailabilityVersion(): number {
    const [version, setVersion] = useState(0);
    useEffect(() => {
        const bump = () => setVersion((v) => v + 1);
        window.addEventListener(ZOOM_AVAILABILITY_EVENT, bump);
        return () => window.removeEventListener(ZOOM_AVAILABILITY_EVENT, bump);
    }, []);
    return version;
}

/**
 * Can OL create the Zoom meeting for this organizer? Asked only while
 * `enabled` (Zoom picked and calendar sync on); an answer is reused for a
 * minute and asked again when the tab regains focus (e.g. after connecting
 * Zoom in the Integrations Hub's tab).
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

    const [refresh, setRefresh] = useState(0);
    useEffect(() => {
        if (!enabled) return;
        const onFocus = () => {
            forgetZoomAvailability();
            setRefresh((r) => r + 1);
        };
        window.addEventListener("focus", onFocus);
        return () => window.removeEventListener("focus", onFocus);
    }, [enabled]);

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
        void fetchZoomAvailability(organizerId, refresh > 0).then((value) => {
            if (!cancelled) setState(toState(value));
        });
        return () => {
            cancelled = true;
        };
    }, [organizerId, enabled, refresh]);

    return state;
}
