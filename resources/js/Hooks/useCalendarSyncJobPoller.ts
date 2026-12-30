import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { CalendarSyncService } from "@/Services/CalendarSyncService";
import type {
    CalendarSyncStatusData,
    CalendarSyncUiStatus,
} from "@/Types/calendar-sync";

type PollerOptions = {
    followUpId: number | string;
    jobId: string | null | undefined;
    initialStatus: CalendarSyncUiStatus | null | undefined;
    intervalMs?: number;
    maxAttempts?: number;
    enabled?: boolean;
    /**
     * Keep polling after a "no Zoho Calendar" answer: a Zoom meeting's job
     * still runs, and its join link is still on the way.
     */
    pollWithoutCalendar?: boolean;
    onStatus?: (data: CalendarSyncStatusData) => void;
};

function mapProxyStatusToUiStatus(
    data: CalendarSyncStatusData,
): CalendarSyncUiStatus {
    if (data.error || data.syncStatus === "failed") return "failed";
    if (data.syncStatus === "synced") return "synced";
    if (data.syncStatus === "pending") return "pending";

    return "pending";
}

export function useCalendarSyncJobPoller({
    followUpId,
    jobId,
    initialStatus,
    intervalMs = 5000,
    maxAttempts = 5,
    enabled = true,
    pollWithoutCalendar = false,
    onStatus,
}: PollerOptions) {
    const service = useMemo(() => new CalendarSyncService(), []);
    const onStatusRef = useRef(onStatus);
    onStatusRef.current = onStatus;

    const [status, setStatus] = useState<CalendarSyncUiStatus | null>(
        initialStatus ?? (jobId ? "pending" : null),
    );
    const [attemptsMade, setAttemptsMade] = useState(0);
    const [hasMaxAttempts, setHasMaxAttempts] = useState(false);
    const [isPolling, setIsPolling] = useState(false);

    useEffect(() => {
        setStatus(initialStatus ?? (jobId ? "pending" : null));
        setAttemptsMade(0);
        setHasMaxAttempts(false);
        // We intentionally do not include intervalMs/maxAttempts to avoid
        // restarting mid-poll when those props change.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [followUpId, jobId, initialStatus]);

    const refresh = useCallback(() => {
        setStatus("pending");
        setAttemptsMade(0);
        setHasMaxAttempts(false);
    }, []);

    useEffect(() => {
        if (!enabled) return;
        // No jobId is still worth polling: right after a save the sync hasn't
        // run yet, and when OL rejects it outright there is never a jobId —
        // the status endpoint answers from the stored row in both cases.
        if (hasMaxAttempts) return;
        if (status !== "pending") return;

        let isMounted = true;

        const pollOnce = async (attempt: number) => {
            if (!isMounted) return;

            setAttemptsMade(attempt);

            try {
                const response = await service.getJobStatus(followUpId);
                if (!isMounted) return;

                const payload = response.data;
                onStatusRef.current?.(payload);

                // No Zoho Calendar: nothing is syncing, so stop and show nothing.
                if (
                    payload.zohoCalendarConnected === false &&
                    !pollWithoutCalendar
                ) {
                    setStatus(null);
                    setIsPolling(false);
                    return;
                }

                const nextStatus = mapProxyStatusToUiStatus(payload);

                if (nextStatus !== "pending") {
                    setStatus(nextStatus);
                    setIsPolling(false);
                    return;
                }

                if (attempt >= maxAttempts) {
                    setHasMaxAttempts(true);
                    setIsPolling(false);
                    return;
                }

                window.setTimeout(
                    () => pollOnce(attempt + 1),
                    intervalMs,
                );
            } catch {
                if (!isMounted) return;

                if (attempt >= maxAttempts) {
                    setHasMaxAttempts(true);
                    setIsPolling(false);
                    return;
                }

                window.setTimeout(
                    () => pollOnce(attempt + 1),
                    intervalMs,
                );
            }
        };

        setIsPolling(true);
        pollOnce(1);

        return () => {
            isMounted = false;
        };
    }, [
        enabled,
        followUpId,
        jobId,
        status,
        hasMaxAttempts,
        intervalMs,
        maxAttempts,
        pollWithoutCalendar,
        service,
    ]);

    return {
        status,
        attemptsMade,
        isPolling,
        hasMaxAttempts,
        refresh,
    };
}
