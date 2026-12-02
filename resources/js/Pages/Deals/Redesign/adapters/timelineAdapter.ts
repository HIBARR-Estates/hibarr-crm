import dayjs from "dayjs";
import relativeTime from "dayjs/plugin/relativeTime";
import { onBehalfOfName } from "@/Components/CrmEvents/onBehalfOf";
import type {
    CrmEvent,
    CrmEventDirection,
    CrmEventStatus,
} from "@/Types/api/crm-event";
import { describeCallEvent, isCallStartedEvent } from "@/lib/crmEvents/callSummary";

export { describeCallEvent, isCallStartedEvent };

dayjs.extend(relativeTime);

export type TimelineFilter = "all" | "agent" | "system" | "external";

export type TimelineDotVariant = "agent" | "system" | "external";

export interface TimelineEventViewModel {
    id: string;
    type: Exclude<TimelineFilter, "all">;
    title: string;
    /** True when `title` is already localized and should not be passed through td(). */
    titleLocalized?: boolean;
    meta: string;
    dot: TimelineDotVariant;
    /** Human summary override from metadata (e.g. "Contact → In Progress"). */
    grouped?: string;
    details?: Array<[string, string, string]>;
    /** Number of changed fields — drives the v2.2 "Category · N fields" label. */
    changeCount?: number;
    preview?: string;
    /** Raw editable comment (metadata.comment) — feeds the edit form. */
    comment?: string;
    categoryName?: string;
    status: CrmEventStatus;
    /** Hide the "Completed" status pill on newly started calls. */
    hideStatusChip?: boolean;
    direction?: CrmEventDirection | null;
    /**
     * Call-specific detail for the `call_*` events: whether a recording exists
     * and where to play it, plus the phone number and duration for the summary.
     */
    call?: {
        phone: string | null;
        durationSeconds: number | null;
        /** Present when audio was captured for this call. */
        recordingId: number | null;
        filename?: string | null;
        /** Stream URL for inline playback. */
        playUrl: string | null;
        /**
         * Download URL for the explicit "save the file" action. It is an
         * authorised app endpoint, not the raw object-storage link — the
         * storage URL is a durable bearer credential and is never exposed.
         */
        downloadUrl: string | null;
        /** Opens the recording in its own tab (Bunny's player for WebM). */
        openUrl: string | null;
        expired: boolean;
        userId?: number | null;
    };
    userId?: number | null;
    /**
     * Recorded by hand via Log Action (custom event type) rather than written
     * by the system as an audit trail. Only these may be edited/deleted.
     */
    isAgentLogged: boolean;
    occurredAt: string;
}

/**
 * Call detail carried by the timeline for `call_*` events.
 *
 * The recording link is what makes a call playable in place: the recording is
 * stamped onto the event's metadata after the upload finishes, so the timeline
 * row for the call already knows which recording belongs to it.
 */
function buildCallDetails(event: CrmEvent): TimelineEventViewModel["call"] {
    const slug = event.event_type?.slug ?? "";
    if (!slug.startsWith("call_")) {
        return undefined;
    }

    const meta = (event.metadata ?? {}) as Record<string, unknown>;
    const recordingId =
        typeof meta.recording_id === "number"
            ? meta.recording_id
            : null;

    return {
        phone:
            typeof meta.phone_number === "string" && meta.phone_number.trim() !== ""
                ? meta.phone_number.trim()
                : null,
        durationSeconds: typeof meta.duration === "number" ? meta.duration : null,
        recordingId,
        filename: typeof meta.filename === "string" ? meta.filename : null,
        // Streams the bytes back with a decodable Content-Type; the object
        // storage link only works as a download.
        playUrl: recordingId !== null ? route("call-recordings.play", recordingId) : null,
        // The download goes through the app as well, so the raw object-storage
        // link never reaches the browser.
        downloadUrl:
            recordingId !== null
                ? route("call-recordings.download", recordingId)
                : null,
        // Offered when the player cannot play the file (WebM recordings play
        // only in Bunny's own player, which this opens in a new tab).
        openUrl:
            recordingId !== null
                ? route("call-recordings.open", recordingId)
                : null,
        // Expiry is not carried in the event metadata; the play endpoint
        // answers 410 for an expired recording and the player surfaces that.
        expired: false,
        userId: event.user_id ?? event.user?.id ?? null,
    };
}

export const FILTER_TO_GENERATION_TYPE: Record<
    Exclude<TimelineFilter, "all">,
    "user_generated" | "system_generated" | "external"
> = {
    agent: "user_generated",
    system: "system_generated",
    external: "external",
};

const STATUS_LABELS: Record<CrmEventStatus, string> = {
    completed: "Completed",
    error_occurred: "Error",
    missed: "Missed",
    rejected: "Rejected",
    voicemail: "Connected · voicemail",
};

const DIRECTION_LABELS: Record<CrmEventDirection, string> = {
    inbound: "Inbound",
    outbound: "Outbound",
};

function toDisplayValue(value: unknown): string {
    if (value === null || value === undefined || value === "") return "—";
    if (
        typeof value === "string" ||
        typeof value === "number" ||
        typeof value === "boolean"
    ) {
        return String(value);
    }
    return JSON.stringify(value);
}

const STATUS_LABEL_KEYS: Record<CrmEventStatus, string> = {
    completed: "pages.deals.timeline.status_completed",
    error_occurred: "pages.deals.timeline.status_error",
    missed: "pages.deals.timeline.status_missed",
    rejected: "pages.deals.timeline.status_rejected",
    voicemail: "pages.deals.view.timeline.status_voicemail",
};

const DIRECTION_LABEL_KEYS: Record<CrmEventDirection, string> = {
    inbound: "pages.deals.timeline.direction_inbound",
    outbound: "pages.deals.timeline.direction_outbound",
};

/** Lang key for a status, or undefined for an unknown one (render the raw value). */
export function getTimelineStatusLabelKey(status: CrmEventStatus): string | undefined {
    return STATUS_LABEL_KEYS[status];
}

/** Lang key for a direction, or undefined for an unknown one. */
export function getTimelineDirectionLabelKey(direction: CrmEventDirection): string | undefined {
    return DIRECTION_LABEL_KEYS[direction];
}

export function getTimelineStatusLabel(status: CrmEventStatus): string {
    return STATUS_LABELS[status] ?? status;
}

/** dr-pill tone class for a status — color-codes the status pill. */
const STATUS_TONES: Record<CrmEventStatus, string> = {
    completed: "dr-pill-green",
    error_occurred: "dr-pill-red",
    missed: "dr-pill-amber",
    rejected: "dr-pill-red",
    voicemail: "dr-pill-blue",
};

export function getTimelineStatusTone(status: CrmEventStatus): string {
    return STATUS_TONES[status] ?? "dr-pill-gray";
}

/** dr-pill tone class for a direction (v2.2: teal inbound, blue outbound). */
export function getTimelineDirectionTone(direction: CrmEventDirection): string {
    return direction === "inbound" ? "dr-pill-teal" : "dr-pill-blue";
}

export function getTimelineDirectionLabel(
    direction: CrmEventDirection,
): string {
    return DIRECTION_LABELS[direction] ?? direction;
}

/**
 * Maps one CRM event to the timeline's view model.
 *
 * `t` is the current locale's translator; only the call summary is localized
 * here — actor names and timestamps stay as-is. Pure callers can pass a
 * function that returns the key unchanged.
 */
export function crmEventToTimelineViewModel(
    event: CrmEvent,
    t: (key: string, options?: Record<string, string | number>) => string,
): TimelineEventViewModel {
    const type: TimelineEventViewModel["type"] =
        event.generation_type === "user_generated"
            ? "agent"
            : event.generation_type === "external"
              ? "external"
              : "system";

    const actor =
        event.user?.name ||
        (type === "system"
            ? t("pages.deals.view.timeline.actor_system")
            : type === "external"
              ? t("pages.deals.view.timeline.actor_external")
              : t("pages.deals.view.timeline.actor_agent"));
    // Call events get a plain-language summary; everything else uses its
    // event-type name.
    const callSummary = describeCallEvent(event, t);
    const eventTypeName = event.event_type?.name;
    const title = callSummary || eventTypeName || t("pages.deals.view.timeline.activity_updated");
    // Event-type names are server English (td at render); the call summary
    // and the fallback are already localised.
    const titleLocalized = callSummary !== null || !eventTypeName;

    const call = buildCallDetails(event);
    const metadata = event.metadata ?? {};
    const behalfName = onBehalfOfName(metadata);
    const actorLabel =
        behalfName !== ""
            ? t("app.impersonation.onBehalfOf", {
                  admin: actor,
                  name: behalfName,
              })
            : actor;
    const meta = `${actorLabel} · ${dayjs(event.occurred_at).fromNow()}`;
    const hideStatusChip = isCallStartedEvent(event);

    const changes = metadata?.changes;
    const grouped =
        typeof metadata?.grouped === "string" ? metadata.grouped : undefined;
    const previewSource =
        (typeof metadata?.comment === "string" && metadata.comment) ||
        (typeof metadata?.message === "string" && metadata.message) ||
        (typeof metadata?.preview === "string" && metadata.preview) ||
        "";

    let details: Array<[string, string, string]> | undefined;
    if (Array.isArray(changes)) {
        details = changes
            .map((item) => {
                if (!item || typeof item !== "object") return null;
                const record = item as Record<string, unknown>;
                const label =
                    typeof record.label === "string"
                        ? record.label
                        : typeof record.field === "string"
                          ? record.field
                          : "";
                if (!label) return null;
                return [
                    label,
                    toDisplayValue(record.from),
                    toDisplayValue(record.to),
                ] as [string, string, string];
            })
            .filter((item): item is [string, string, string] => !!item);
    } else if (changes && typeof changes === "object") {
        details = Object.entries(changes as Record<string, unknown>).map(
            ([label, value]) => {
                if (value && typeof value === "object" && !Array.isArray(value)) {
                    const rec = value as Record<string, unknown>;
                    return [label, toDisplayValue(rec.from), toDisplayValue(rec.to)];
                }
                return [label, "—", toDisplayValue(value)];
            },
        );
    }

    const dot: TimelineDotVariant =
        type === "agent" ? "agent" : type === "external" ? "external" : "system";

    return {
        id: event.uuid,
        type,
        title,
        titleLocalized,
        meta,
        dot,
        grouped: grouped || undefined,
        details: details && details.length > 0 ? details : undefined,
        changeCount: details?.length,
        preview: previewSource ? `"${previewSource}"` : undefined,
        comment:
            typeof metadata?.comment === "string" ? metadata.comment : undefined,
        categoryName: event.event_type?.category?.name,
        status: event.status,
        hideStatusChip,
        direction: event.direction,
        call,
        userId: event.user_id ?? event.user?.id ?? null,
        // Mirrors CrmEventController::isAgentLoggedEvent — a custom (non
        // system-seeded) event type means a person logged this by hand.
        isAgentLogged: event.event_type?.is_system === false,
        occurredAt: event.occurred_at,
    };
}
