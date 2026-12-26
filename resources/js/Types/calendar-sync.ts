export type CalendarSyncUiStatus = "pending" | "synced" | "failed";

export type CalendarSyncError = {
    code: string;
    message: string;
} | null;

export interface CalendarSyncStatusData {
    jobId: string | null;
    syncStatus: CalendarSyncUiStatus | null;
    eventUid: string | null;
    /** The meeting's current link: set by OL once it created a Zoom meeting. */
    meetingLink?: string | null;
    error: CalendarSyncError;
    /**
     * False when the host has no Zoho Calendar connected: there is no sync,
     * so the meeting shows no sync state at all.
     */
    zohoCalendarConnected?: boolean;
}

export interface CalendarSyncRetryResult {
    /** False when OL rejected the retry — `message` says why. */
    ok: boolean;
    data: CalendarSyncStatusData;
    message?: string;
}

export interface CalendarSyncStatusResponse {
    status: string;
    message?: string;
    data: CalendarSyncStatusData;
}
