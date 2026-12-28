import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { CalendarSyncService } from "@/Services/CalendarSyncService";
import { useCalendarSyncJobPoller } from "@/Hooks/useCalendarSyncJobPoller";
import type {
    CalendarSyncStatusData,
    CalendarSyncUiStatus,
} from "@/Types/calendar-sync";
import type { DealFollowup } from "@/Types/api/deal-followup";

export const CALENDAR_SYNC_FLAG = "integrations.zoho-calendar-sync";

/** Window event fired when OL has created a meeting's Zoom link. */
export const MEETING_LINK_READY_EVENT = "crm:meeting-link-ready";

export type MeetingLinkReadyDetail = {
    followUpId: number;
    meetingLink: string;
};

/**
 * Tell views that keep their own copy of a meeting (the deal workspace list)
 * that its Zoom link exists; a page reload alone does not re-seed them.
 */
export function announceMeetingLink(
    followUpId: number,
    meetingLink: string,
): void {
    window.dispatchEvent(
        new CustomEvent<MeetingLinkReadyDetail>(MEETING_LINK_READY_EVENT, {
            detail: { followUpId, meetingLink },
        }),
    );
}

/** Creator or host — the only people the sync endpoints answer. */
export function canManageCalendarSync(
    followup: DealFollowup | null | undefined,
    userId: number | null | undefined,
): boolean {
    if (!followup || !userId) return false;
    // `added_by` is the loaded user on detail payloads, a bare id on others.
    const addedBy = followup.added_by as unknown as
        | { id?: number }
        | number
        | null
        | undefined;
    const addedById = typeof addedBy === "number" ? addedBy : addedBy?.id;

    return addedById === userId || followup.host_id === userId;
}

const reloadedForLink = new Set<number>();

/** At most one reload per meeting per page load. */
/**
 * A Zoom meeting OL creates or created (the server's hasZoomWork): its sync
 * job makes the Zoom meeting, with or without a calendar.
 */
export function isZoomWork(followup: DealFollowup): boolean {
    return (
        followup.location === "zoom" &&
        (!String(followup.meeting_link ?? "").trim() ||
            followup.meeting_provider === "zoom")
    );
}

function reloadForMeetingLink(followUpId: number): void {
    if (reloadedForLink.has(followUpId)) return;
    reloadedForLink.add(followUpId);
    router.reload({ preserveScroll: true, preserveState: true } as never);
}

/**
 * One meeting's calendar sync: its live status (polled while pending), the
 * last failure reason, and a retry. Errors stay English source strings —
 * translate at the render site.
 */
export default function useCalendarSync(
    followup: DealFollowup,
    enabled: boolean,
) {
    const service = useMemo(() => new CalendarSyncService(), []);
    const [jobId, setJobId] = useState<string | null>(
        followup.zoho_calendar_job_id ?? null,
    );
    const [syncStatus, setSyncStatus] = useState<CalendarSyncUiStatus | null>(
        followup.zoho_calendar_sync_status ?? null,
    );
    const [error, setError] = useState<string | null>(
        followup.zoho_calendar_sync_error ?? null,
    );
    const [retrying, setRetrying] = useState(false);
    // The host has no Zoho Calendar connected: no sync state is shown.
    const [noZohoCalendar, setNoZohoCalendar] = useState(false);
    // The one-off check of a stored state has answered (or failed).
    const [storedChecked, setStoredChecked] = useState(false);
    // The meeting currently shown — a retry that resolves after a switch
    // must not write its result onto the next meeting.
    const activeFollowUpIdRef = useRef(followup.id);
    activeFollowUpIdRef.current = followup.id;
    // Bumped by each retry: an older "no Zoho Calendar" answer still in
    // flight must not hide the attempt the retry just started.
    const attemptRef = useRef(0);

    // A different meeting starts from its own stored state.
    useEffect(() => {
        setJobId(followup.zoho_calendar_job_id ?? null);
        setSyncStatus(followup.zoho_calendar_sync_status ?? null);
        setError(followup.zoho_calendar_sync_error ?? null);
        setRetrying(false);
        setNoZohoCalendar(false);
        setStoredChecked(false);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- reseed per meeting, not per re-render
    }, [followup.id]);

    const zoomWork = isZoomWork(followup);

    // One status answer, from a poll or the stored-failure check. Each answer
    // sets the "no Zoho Calendar" flag afresh: the host may connect it while
    // a Zoom job is still being polled.
    const applyStatus = (data: CalendarSyncStatusData) => {
        const noCalendar = data.zohoCalendarConnected === false;
        setNoZohoCalendar(noCalendar);
        // A Zoom meeting's job goes on: keep its state and link.
        if (noCalendar && !zoomWork) return;
        if (data.jobId !== undefined) setJobId(data.jobId);
        if (data.syncStatus) setSyncStatus(data.syncStatus);
        setError(data.error?.message ?? null);
        // OL just created the Zoom meeting: reload so the page shows Join.
        if (
            data.syncStatus === "synced" &&
            data.meetingLink &&
            !followup.meeting_link
        ) {
            announceMeetingLink(followup.id, data.meetingLink);
            reloadForMeetingLink(followup.id);
        }
    };

    const { status, hasMaxAttempts, refresh } = useCalendarSyncJobPoller({
        followUpId: followup.id,
        jobId,
        initialStatus: syncStatus,
        enabled,
        intervalMs: 5000,
        maxAttempts: 5,
        pollWithoutCalendar: zoomWork,
        onStatus: applyStatus,
    });

    // A stored failure, or a Zoom meeting already synced, is not polled. Ask
    // once: the row disappears when the host has no Zoho Calendar, and
    // otherwise shows the job's current state. A synced Zoom meeting says
    // nothing about a calendar, so its row waits for that answer.
    const storedStatus = followup.zoho_calendar_sync_status ?? null;
    const checkStored =
        storedStatus === "failed" || (zoomWork && storedStatus === "synced");
    useEffect(() => {
        if (!enabled || !checkStored) return;
        const requestFollowUpId = followup.id;
        const requestAttempt = attemptRef.current;
        service
            .getJobStatus(requestFollowUpId)
            .then((response) => {
                if (
                    activeFollowUpIdRef.current === requestFollowUpId &&
                    attemptRef.current === requestAttempt &&
                    response.data
                ) {
                    applyStatus(response.data);
                    // Only a usable answer releases a synced Zoom meeting's row.
                    setStoredChecked(true);
                }
            })
            .catch(() => {
                // Keep showing a stored failure; a synced Zoom meeting's row
                // stays hidden, since whether there is a calendar is unknown.
            });
        // applyStatus is rebuilt each render; zoomWork is what it depends on.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled, followup.id, checkStored, service, zoomWork]);

    const retry = useCallback(async () => {
        const requestFollowUpId = followup.id;
        const isCurrent = () =>
            activeFollowUpIdRef.current === requestFollowUpId;

        attemptRef.current += 1;
        setRetrying(true);
        try {
            const result = await service.retry(requestFollowUpId);
            if (!isCurrent()) return;
            const noCalendar = result.data.zohoCalendarConnected === false;
            setNoZohoCalendar(noCalendar);
            // A Zoom meeting is retried all the same; any other meeting has
            // nothing to retry into.
            if (noCalendar && !zoomWork) return;
            setJobId(result.data.jobId ?? null);
            setSyncStatus(
                result.data.syncStatus ?? (result.ok ? "pending" : "failed"),
            );
            setError(
                result.ok
                    ? null
                    : result.message ||
                          result.data.error?.message ||
                          "Calendar sync failed.",
            );
            // A retry that returns the same jobId/status wouldn't restart the
            // poller on its own — reset it so an exhausted poll resumes.
            if (result.ok) refresh();
        } catch {
            if (!isCurrent()) return;
            setSyncStatus("failed");
            setError("Could not reach the server to retry the sync.");
        } finally {
            // The switch already reset `retrying` for the new meeting.
            if (isCurrent()) setRetrying(false);
        }
    }, [followup.id, refresh, service, zoomWork]);

    // No Zoho Calendar: no calendar sync to show, whatever the meeting. A Zoom
    // meeting is still shown, as such, when it could not be created or is
    // still unfinished after the last poll (with Refresh to ask again).
    const zoomOnly = noZohoCalendar && zoomWork;
    const zoomNeedsAction =
        status === "failed" || (status === "pending" && hasMaxAttempts);
    // A synced Zoom meeting isn't called "Zoho Calendar: Synced" before the
    // check says the host has a calendar.
    const awaitingCalendarCheck =
        zoomWork && status === "synced" && storedStatus === "synced" && !storedChecked;
    return {
        status: noZohoCalendar
            ? zoomOnly && zoomNeedsAction
                ? status
                : null
            : awaitingCalendarCheck
              ? null
              : status,
        zoomOnly,
        error,
        retry,
        retrying,
        hasMaxAttempts,
        refresh,
    };
}
