import { Spin, Button } from "antd";
import {
    CheckCircleOutlined,
    CloseCircleOutlined,
} from "@ant-design/icons";
import type { DealFollowup } from "@/Types/api/deal-followup";
import useCalendarSync, { canManageCalendarSync } from "@/Hooks/useCalendarSync";
import { useTd } from "@/Hooks/useDynamicTranslation";
import type { ReactNode } from "react";

type Props = {
    followup: DealFollowup;
    featureEnabled: boolean;
    isCreator: boolean;
    /** Lets the meeting's host see it too — the sync endpoints answer creator or host. */
    currentUserId?: number | null;
    /**
     * Shown as a row heading beside the pill. Rendered here so the heading
     * disappears with the pill (no sync to show, e.g. no Zoho Calendar).
     */
    rowLabel?: string;
};

/** Legacy (antd) sync pill — same state and retry as MeetingCalendarSyncRow. */
export default function CalendarSyncStatus({
    followup,
    featureEnabled,
    isCreator,
    currentUserId,
    rowLabel,
}: Props) {
    const { td } = useTd();
    const show =
        featureEnabled &&
        (isCreator || canManageCalendarSync(followup, currentUserId)) &&
        Boolean(
            followup?.zoho_calendar_job_id ||
                followup?.zoho_calendar_sync_status,
        );

    // Hooks run unconditionally — the early return comes after them.
    const { status, error, retry, retrying, hasMaxAttempts, refresh, zoomOnly } =
        useCalendarSync(followup, show);
    // No Zoho Calendar: only a Zoom meeting that failed is shown, under its own name.
    const label = zoomOnly ? td("Zoom meeting", { source: "en" }) : rowLabel;

    if (!show || !status) return null;

    const wrap = (pill: ReactNode) =>
        label ? (
            <div className="flex items-center gap-3 px-4 py-3">
                <span className="text-[11px] font-semibold text-slate-400 uppercase tracking-wide w-24 shrink-0">
                    {label}
                </span>
                {pill}
            </div>
        ) : (
            pill
        );

    if (status === "synced") {
        return wrap(
            <span className="inline-flex items-center gap-2 text-[12px] font-medium rounded-full px-2 py-1 bg-emerald-50 text-emerald-700 border border-emerald-100">
                <CheckCircleOutlined />
                {td("Synced", { source: "en" })}
            </span>
        );
    }

    if (status === "failed") {
        return wrap(
            <span
                className="inline-flex items-center gap-2 text-[12px] font-medium rounded-full px-2 py-1 bg-red-50 text-red-700 border border-red-100"
                title={error ?? undefined}
            >
                <CloseCircleOutlined />
                <span>{error ? `Sync failed: ${error}` : "Sync failed"}</span>
                <Button
                    type="link"
                    size="small"
                    className="!px-0"
                    onClick={() => void retry()}
                    loading={retrying}
                    disabled={retrying}
                >
                    {td("Retry sync", { source: "en" })}
                </Button>
            </span>
        );
    }

    return wrap(
        <span className="inline-flex items-center gap-2 text-[12px] font-medium rounded-full px-2 py-1 bg-amber-50 text-amber-700 border border-amber-100">
            <Spin size="small" />
            <span>
                {zoomOnly
                    ? td("Still waiting for Zoom", { source: "en" })
                    : hasMaxAttempts
                      ? "Sync pending"
                      : "Syncing to calendar…"}
            </span>
            {hasMaxAttempts && (
                <Button
                    type="link"
                    size="small"
                    className="!px-0"
                    onClick={() => refresh()}
                >
                    {td("Refresh", { source: "en" })}
                </Button>
            )}
        </span>
    );
}
