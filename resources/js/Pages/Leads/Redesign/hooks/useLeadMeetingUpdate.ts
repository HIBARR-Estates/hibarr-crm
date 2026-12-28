import { useCallback, useState } from "react";
import { usePage } from "@inertiajs/react";
import { message } from "antd";
import type { DealFollowup } from "@/Types/api/deal-followup";
import type { Lead } from "@/Types/api/leads";
import { useApiMutate } from "@/lib/api/client";
import { ApiResponse } from "@/lib/api/types";
import { errorFormatter } from "@/lib/api/utils/common";
import { isLoading } from "@/lib/utils";
import { getBrowserTimezone, persistUserTimezoneOnce } from "@/lib/userTimezone";
import {
    formatMeetingDateForApi,
    formatMeetingTimeForApi,
    locationForPayload,
    meetingLinkForPayload,
    isZoomAutoCreateEnabled,
    requiresPastedMeetingLink,
    requiresMeetingParticipants,
    requiresPhysicalLocationDetail,
} from "@/Components/Redesign/meeting/meetingFormUtils";
import type { LeadMeetingCreateInput } from "./useLeadMeetingCreate";
import { useLeadWorkspace } from "../context/LeadWorkspaceContext";

interface FollowUpUpdatePayload {
    id: number;
    lead_id: number;
    deal_id?: number;
    next_follow_up_date: string;
    start_time: string;
    meeting_type_id?: number;
    location: string;
    meeting_link?: string;
    duration?: number | null;
    reminders: LeadMeetingCreateInput["reminders"];
    remark?: string;
    participants?: number[];
    status?: string;
    timezone?: string;
}

export default function useLeadMeetingUpdate(lead: Lead) {
    const [errors, setErrors] = useState<string[]>([]);
    const { props } = usePage();
    const { setLeadFollowUps } = useLeadWorkspace();

    const { mutate, status } = useApiMutate<
        FollowUpUpdatePayload,
        DealFollowup,
        ApiResponse<DealFollowup>
    >(route("deals.follow_up_update"), "POST");

    const updateMeeting = useCallback(
        (
            followupId: number,
            input: LeadMeetingCreateInput & { dealId?: number | null },
            onSuccess?: () => void,
            statusOverride?: string,
        ) => {
            if (statusOverride !== "cancelled") {
                const validationErrors: string[] = [];
                if (
                    requiresMeetingParticipants(input.platform) &&
                    input.participants.length === 0
                ) {
                    validationErrors.push(
                        "At least one participant is required for Zoho Meeting.",
                    );
                }
                if (
                    requiresPastedMeetingLink(
                input.platform,
                isZoomAutoCreateEnabled(props.featureFlags, input.hostId, {
                    editing: true,
                }),
            ) &&
                    !input.meetingLink.trim()
                ) {
                    validationErrors.push(
                        "Please paste a meeting link from your video provider.",
                    );
                }
                if (
                    requiresPhysicalLocationDetail(input.platform) &&
                    !input.locationDetail.trim()
                ) {
                    validationErrors.push(
                        "Please enter the meeting location.",
                    );
                }
                if (validationErrors.length > 0) {
                    setErrors(validationErrors);
                    return;
                }
            }

            persistUserTimezoneOnce(props.auth?.user?.timezone, props.auth?.user?.timezone_locked);

            const payload: FollowUpUpdatePayload = {
                id: followupId,
                lead_id: lead.id,
                // A meeting booked on the lead alone is saved through the lead.
                deal_id: input.dealId ?? undefined,
                next_follow_up_date: formatMeetingDateForApi(input.date),
                start_time: formatMeetingTimeForApi(input.startTime),
                meeting_type_id: input.meetingTypeId ?? undefined,
                location: locationForPayload(
                    input.platform,
                    input.locationDetail,
                ),
                meeting_link: meetingLinkForPayload(
                    input.platform,
                    input.meetingLink,
                ),
                duration: input.duration,
                reminders: input.reminders,
                remark: input.remark.trim(),
                participants: input.participants,
                status: statusOverride,
                // The zone the form's wall clock is in (the meeting's stored
                // one); browser-local only for legacy rows without one.
                timezone: input.timezone || getBrowserTimezone(),
            };

            setErrors([]);
            mutate(payload, {
                onSuccess: (response) => {
                    // Reply::error answers 200 with status "fail": nothing was
                    // saved, so keep the editor open with the reason.
                    if (response?.status !== "success") {
                        setErrors([response?.message || "Failed to update meeting"]);
                        return;
                    }
                    setErrors([]);
                    message.success(
                        statusOverride === "cancelled"
                            ? "Meeting cancelled"
                            : "Meeting updated",
                    );
                    if (response?.data) {
                        const updated = response.data;
                        setLeadFollowUps((prev) =>
                            prev.map((item) =>
                                item.id === updated.id ? updated : item,
                            ),
                        );
                    }
                    onSuccess?.();
                },
                onError: (errorResponse) => {
                    const formatted = errorFormatter(errorResponse);
                    const responseErrors = Object.values(
                        formatted.errors || {},
                    ).flat();
                    setErrors(
                        responseErrors.length > 0
                            ? responseErrors
                            : [formatted.message || "Failed to update meeting"],
                    );
                },
            });
        },
        [lead.id, mutate, props.auth?.user?.timezone, setLeadFollowUps],
    );

    const clearErrors = useCallback(() => setErrors([]), []);

    return {
        updateMeeting,
        isUpdating: isLoading({ status }),
        errors,
        clearErrors,
    };
}
