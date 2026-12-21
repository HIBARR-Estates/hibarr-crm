import { useCallback, useState } from "react";
import { usePage } from "@inertiajs/react";
import { message } from "antd";
import type { Deal } from "@/Types/api/deals";
import type { DealFollowup, Reminder } from "@/Types/api/deal-followup";
import { useApiMutate } from "@/lib/api/client";
import { ApiResponse } from "@/lib/api/types";
import { errorFormatter } from "@/lib/api/utils/common";
import { isLoading } from "@/lib/utils";
import { persistUserTimezoneOnce } from "@/lib/userTimezone";
import useTranslation from "@/Hooks/useTranslation";
import useCalendarSyncCreateWatch from "@/Hooks/useCalendarSyncCreateWatch";
import type { MeetingPlatform } from "@/Components/Redesign/meeting/meetingFormUtils";
import {
    canUseZohoMeeting,
    formatMeetingDateForApi,
    formatMeetingTimeForApi,
    isMeetingStartInFuture,
    locationForPayload,
    meetingLinkForPayload,
    requiresManualMeetingLink,
    isZoomAutoCreateEnabled,
    requiresPastedMeetingLink,
    requiresMeetingParticipants,
    requiresPhysicalLocationDetail,
    usesAutoMeetingLink,
} from "@/Components/Redesign/meeting/meetingFormUtils";
import { useDealWorkspace } from "../context/DealWorkspaceContext";

export interface DealMeetingCreateInput {
    meetingTypeId: number | null;
    date: string;
    startTime: string;
    endTime: string;
    duration: number | null;
    platform: MeetingPlatform;
    locationDetail: string;
    meetingLink: string;
    participants: number[];
    hostId: number | null;
    remark: string;
    reminders: Reminder[];
    /** IANA zone the date/time were entered in — see MeetingFormState. */
    timezone?: string;
    sourceEmailMessageId?: string | null;
}

interface FollowUpStorePayload {
    deal_id: number;
    next_follow_up_date: string;
    start_time: string;
    meeting_type_id?: number;
    location: string;
    meeting_link?: string;
    duration?: number | null;
    reminders: Reminder[];
    remark?: string;
    participants?: number[];
    host_id?: number | null;
    timezone?: string;
    source_email_message_id?: string;
}

function dealHasAgent(deal: Deal): boolean {
    return (
        deal.agent_id != null ||
        (deal.lead_agent != null && deal.lead_agent.id != null)
    );
}

export default function useDealMeetingCreate(deal: Deal) {
    const { t } = useTranslation();
    const [errors, setErrors] = useState<string[]>([]);
    const { setDealFollowUps } = useDealWorkspace();
    const { props } = usePage();
    const watchCalendarSync = useCalendarSyncCreateWatch();

    const { mutate, status } = useApiMutate<
        FollowUpStorePayload,
        DealFollowup,
        ApiResponse<DealFollowup>
    >(route("deals.follow_up_store"), "POST");

    const createMeeting = useCallback(
        (input: DealMeetingCreateInput, onSuccess?: () => void) => {
            const validationErrors: string[] = [];

            if (!dealHasAgent(deal)) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.no_agent"),
                );
            }

            if (!input.meetingTypeId) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.select_meeting_type"),
                );
            }

            if (!input.date) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.select_date"),
                );
            }

            if (!input.startTime) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.select_start_time"),
                );
            } else if (
                input.date &&
                !isMeetingStartInFuture(input.date, input.startTime, input.timezone)
            ) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.start_time_future"),
                );
            }

            if (!input.platform) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.select_platform"),
                );
            }

            if (
                usesAutoMeetingLink(input.platform) &&
                !canUseZohoMeeting(props.auth?.user?.email)
            ) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.zoho_email_only"),
                );
            }

            if (
                requiresMeetingParticipants(input.platform) &&
                input.participants.length === 0
            ) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.participants_required"),
                );
            }

            if (
                requiresPastedMeetingLink(
                input.platform,
                isZoomAutoCreateEnabled(props.featureFlags, input.hostId),
            ) &&
                !input.meetingLink.trim()
            ) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.paste_meeting_link"),
                );
            }

            if (
                requiresPhysicalLocationDetail(input.platform) &&
                !input.locationDetail.trim()
            ) {
                validationErrors.push(
                    t("pages.deals.workspace.meetings.validation.enter_location"),
                );
            }

            if (validationErrors.length > 0) {
                setErrors(validationErrors);
                return;
            }

            persistUserTimezoneOnce(props.auth?.user?.timezone, props.auth?.user?.timezone_locked);

            const payload: FollowUpStorePayload = {
                deal_id: deal.id,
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
                host_id: input.hostId,
                timezone: input.timezone || undefined,
            };

            if (input.sourceEmailMessageId) {
                payload.source_email_message_id = input.sourceEmailMessageId;
            }

            setErrors([]);
            mutate(payload, {
                onSuccess: (response) => {
                    setErrors([]);
                    message.success(t("pages.deals.workspace.meetings.messages.scheduled"));
                    if (response?.data) {
                        const created = response.data;
                        setDealFollowUps((prev) => [created, ...prev]);
                    }
                    watchCalendarSync(response?.data);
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
                            : [formatted.message || t("pages.deals.workspace.meetings.messages.schedule_failed")],
                    );
                },
            });
        },
        [deal, mutate, props.auth?.user?.timezone, setDealFollowUps, t, watchCalendarSync],
    );

    const clearErrors = useCallback(() => setErrors([]), []);

    return {
        createMeeting,
        isCreating: isLoading({ status }),
        errors,
        clearErrors,
    };
}
