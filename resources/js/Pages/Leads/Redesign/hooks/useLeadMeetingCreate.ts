import { useCallback, useState } from "react";
import { usePage } from "@inertiajs/react";
import { Modal } from "antd";
import dayjs from "dayjs";
import type { Lead } from "@/Types/api/leads";
import type { DealFollowup, Reminder } from "@/Types/api/deal-followup";
import { useApiMutate } from "@/lib/api/client";
import { ApiResponse } from "@/lib/api/types";
import { errorFormatter } from "@/lib/api/utils/common";
import { isLoading } from "@/lib/utils";
import { persistUserTimezoneOnce } from "@/lib/userTimezone";
import useCalendarSyncCreateWatch from "@/Hooks/useCalendarSyncCreateWatch";
import type { MeetingPlatform } from "@/Components/Redesign/meeting/meetingFormUtils";
import {
    canUseZohoMeeting,
    formatMeetingDateForApi,
    formatMeetingTimeForApi,
    isMeetingStartInFuture,
    locationForPayload,
    meetingLinkForPayload,
    isZoomAutoCreateEnabled,
    requiresPastedMeetingLink,
    requiresMeetingParticipants,
    requiresPhysicalLocationDetail,
    usesAutoMeetingLink,
} from "@/Components/Redesign/meeting/meetingFormUtils";
import { useLeadWorkspace } from "../context/LeadWorkspaceContext";
import { useTd } from "@/Hooks/useDynamicTranslation";

export interface LeadMeetingCreateInput {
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
    dealId?: number | null;
    /** When true, skip the soft duplicate-meeting warning. */
    confirmDuplicate?: boolean;
    sourceEmailMessageId?: string | null;
}

interface FollowUpStorePayload {
    lead_id: number;
    deal_id?: number;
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

/**
 * Whether the entered start lands within a minute of an existing meeting.
 * The entered date/time are read as `timezone`'s wall clock (the zone picked
 * in the form), falling back to the browser's only when none is given.
 */
function timesOverlap(
    aDate: string,
    aStart: string,
    existingDateTime: string | null | undefined,
    timezone?: string | null,
): boolean {
    if (!aDate || !aStart || !existingDateTime) return false;
    const wallClock = `${aDate}T${aStart.length === 5 ? `${aStart}:00` : aStart}`;
    let aMs = new Date(wallClock).getTime();
    if (timezone) {
        try {
            aMs = dayjs.tz(wallClock, timezone).valueOf();
        } catch {
            // Unknown zone — keep the browser-local reading.
        }
    }
    const bMs = new Date(existingDateTime).getTime();
    if (Number.isNaN(aMs) || Number.isNaN(bMs)) return false;
    return Math.abs(aMs - bMs) < 60_000;
}

function extractFollowUp(response: unknown): DealFollowup | null {
    if (!response || typeof response !== "object") return null;
    const body = response as Record<string, unknown>;
    if (body.status && body.status !== "success") return null;
    const data = body.data;
    if (data && typeof data === "object" && "id" in data) {
        return data as DealFollowup;
    }
    return null;
}

export type LeadMeetingCreateOptions = {
    onSuccess?: () => void;
    /** Validation failure, API error, or cancelled duplicate confirm. */
    onFailure?: (errors: string[]) => void;
    /** Skip the automatic success toast (e.g. chained deal+meeting creates). */
    suppressSuccessToast?: boolean;
    /** Skip soft-duplicate confirmation (use after deal already exists in a chain). */
    skipDuplicateCheck?: boolean;
};

function normalizeCreateOptions(
    optionsOrSuccess?: LeadMeetingCreateOptions | (() => void),
): LeadMeetingCreateOptions {
    if (typeof optionsOrSuccess === "function") {
        return { onSuccess: optionsOrSuccess };
    }
    return optionsOrSuccess ?? {};
}

/**
 * Field-level validation shared between the standalone "Add meeting" flow
 * and any inline caller (e.g. the qualification outcome step) that submits
 * a `MeetingFormState`-shaped input outside of `useLeadMeetingCreate`.
 */
export function validateMeetingForm(
    input: LeadMeetingCreateInput,
    ctx: {
        hasOwnerOrDeal: boolean;
        userEmail?: string | null;
        /** Zoom auto-create on: a Zoom meeting needs no pasted link. */
        zoomAutoCreate?: boolean;
    },
): string[] {
    const validationErrors: string[] = [];

    if (!ctx.hasOwnerOrDeal) {
        validationErrors.push(
            "This lead has no owner assigned. Assign an owner or link a deal before booking a meeting.",
        );
    }

    if (!input.meetingTypeId) {
        validationErrors.push("Please select a meeting type.");
    }

    if (!input.date) {
        validationErrors.push("Please select a meeting date.");
    }

    if (!input.startTime) {
        validationErrors.push("Please select a start time.");
    } else if (
        input.date &&
        !isMeetingStartInFuture(input.date, input.startTime, input.timezone)
    ) {
        validationErrors.push(
            "Start time must be at least 5 minutes in the future.",
        );
    }

    if (!input.platform) {
        validationErrors.push("Please select a platform.");
    }

    if (
        usesAutoMeetingLink(input.platform) &&
        !canUseZohoMeeting(ctx.userEmail)
    ) {
        validationErrors.push(
            "Zoho Meeting is only available for @hibarr.de email accounts.",
        );
    }

    if (
        requiresMeetingParticipants(input.platform) &&
        input.participants.length === 0
    ) {
        validationErrors.push(
            "At least one participant is required for Zoho Meeting.",
        );
    }

    if (
        requiresPastedMeetingLink(input.platform, ctx.zoomAutoCreate ?? false) &&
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
        validationErrors.push("Please enter the meeting location.");
    }

    return validationErrors;
}

export default function useLeadMeetingCreate(lead: Lead) {
    const { td } = useTd();
    const [errors, setErrors] = useState<string[]>([]);
    const { props } = usePage();
    const { leadFollowUps, addLeadFollowUp } = useLeadWorkspace();
    const watchCalendarSync = useCalendarSyncCreateWatch();

    const { mutate, status } = useApiMutate<
        FollowUpStorePayload,
        DealFollowup,
        ApiResponse<DealFollowup>
    >(route("deals.follow_up_store"), "POST");

    const submitMeeting = useCallback(
        (
            input: LeadMeetingCreateInput,
            options: LeadMeetingCreateOptions = {},
        ) => {
            persistUserTimezoneOnce(props.auth?.user?.timezone, props.auth?.user?.timezone_locked);

            const payload: FollowUpStorePayload = {
                lead_id: lead.id,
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

            if (input.dealId) {
                payload.deal_id = input.dealId;
            }

            if (input.sourceEmailMessageId) {
                payload.source_email_message_id = input.sourceEmailMessageId;
            }

            setErrors([]);
            mutate(payload, {
                suppressSuccessToast: options.suppressSuccessToast,
                onSuccess: (response) => {
                    setErrors([]);
                    const followUp = extractFollowUp(response);
                    if (followUp) {
                        // Patch local list immediately — don't wait on deferred reload.
                        addLeadFollowUp(followUp);
                    }
                    watchCalendarSync(followUp);
                    // Success toast comes from useApiMutate unless suppressed.
                    options.onSuccess?.();
                },
                onError: (errorResponse) => {
                    const formatted = errorFormatter(errorResponse);
                    const responseErrors = Object.values(
                        formatted.errors || {},
                    ).flat();
                    const nextErrors =
                        responseErrors.length > 0
                            ? responseErrors
                            : [
                                  formatted.message ||
                                      "Failed to schedule meeting",
                              ];
                    setErrors(nextErrors);
                    options.onFailure?.(nextErrors);
                },
            });
        },
        [addLeadFollowUp, lead.id, mutate, props.auth?.user?.timezone, watchCalendarSync],
    );

    const createMeeting = useCallback(
        (
            input: LeadMeetingCreateInput,
            optionsOrSuccess?: LeadMeetingCreateOptions | (() => void),
        ) => {
            const options = normalizeCreateOptions(optionsOrSuccess);
            const validationErrors = validateMeetingForm(input, {
                hasOwnerOrDeal: Boolean(lead.lead_owner?.id) || Boolean(input.dealId),
                userEmail: props.auth?.user?.email,
                zoomAutoCreate: isZoomAutoCreateEnabled(
                    props.featureFlags,
                    input.hostId,
                ),
            });

            if (validationErrors.length > 0) {
                setErrors(validationErrors);
                options.onFailure?.(validationErrors);
                return;
            }

            if (!input.confirmDuplicate && !options.skipDuplicateCheck) {
                const participantSet = new Set(input.participants);
                const duplicate = (leadFollowUps ?? []).some((existing) => {
                    const existingParticipants = (existing.participants ??
                        []) as number[];
                    const timeMatch = timesOverlap(
                        input.date,
                        input.startTime,
                        existing.next_follow_up_date as string | undefined,
                        input.timezone,
                    );
                    if (!timeMatch) return false;
                    if (participantSet.size === 0) return true;
                    return existingParticipants.some((id) =>
                        participantSet.has(Number(id)),
                    );
                });

                if (duplicate) {
                    Modal.confirm({
                        title: td("Possible duplicate meeting", { source: "en" }),
                        content:
                            "A meeting already exists at this date and time with overlapping participants. Create another anyway?",
                        okText: "Create anyway",
                        cancelText: "Cancel",
                        onOk: () =>
                            submitMeeting(
                                { ...input, confirmDuplicate: true },
                                options,
                            ),
                        onCancel: () =>
                            options.onFailure?.([
                                "Meeting creation cancelled.",
                            ]),
                    });
                    return;
                }
            }

            submitMeeting(input, options);
        },
        [lead.lead_owner?.id, leadFollowUps, props.auth?.user?.email, submitMeeting],
    );

    const clearErrors = useCallback(() => setErrors([]), []);

    return {
        createMeeting,
        isCreating: isLoading({ status }),
        errors,
        clearErrors,
    };
}
