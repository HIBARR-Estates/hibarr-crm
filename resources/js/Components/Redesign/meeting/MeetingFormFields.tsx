import { type ReactNode, useEffect, useMemo, useState } from "react";
import { usePage } from "@inertiajs/react";
import dayjs from "dayjs";
import { useTd } from "@/Hooks/useDynamicTranslation";
import useTranslation from "@/Hooks/useTranslation";
import Button from "@/Components/Redesign/primitives/Button";
import Icon from "@/Components/Redesign/primitives/Icon";
import MenuSelect from "@/Components/Redesign/primitives/MenuSelect";
import { ModalField } from "@/Components/Redesign/primitives/Modal";
import { REDESIGN_TOKENS as T } from "@/Components/Redesign/tokens";
import AssigneeField from "@/Components/Redesign/fields/AssigneeField";
import HostField from "@/Components/Redesign/fields/HostField";
import type { PersonOption } from "@/Components/Redesign/primitives/PeoplePicker";
import useMeetingHostFlag from "@/Hooks/useMeetingHostFlag";
import useZoomAvailability from "@/Hooks/useZoomAvailability";
import type { Reminder } from "@/Types/api/deal-followup";
import {
    DEFAULT_MEETING_REMINDERS,
    MEETING_DURATION_OPTIONS,
    MEETING_MODE_OPTIONS,
    PHYSICAL_VENUE_OPTIONS,
    VIDEO_PROVIDER_OPTIONS,
    MeetingFormState,
    MeetingMode,
    PhysicalVenue,
    VideoProvider,
    addMinutesToTime,
    buildExternalMeetingCreateUrl,
    canUseZohoMeeting,
    defaultPlatformForMode,
    defaultVideoProvider,
    diffMinutesBetweenTimes,
    isPhysicalPlatform,
    isVideoPlatform,
    modeFromPlatform,
    reminderLabel,
    requiresManualMeetingLink,
    supportsExternalMeetingCreate,
    usesAutoMeetingLink,
    isZoomCalendarSyncOn,
    setZoomDefaultOrganizer,
} from "./meetingFormUtils";
import MeetingTimezoneField from "./MeetingTimezoneField";
import useMeetingUiLabel from "@/Components/Redesign/meeting/useMeetingUiLabel";

interface MeetingFormFieldsProps {
    form: MeetingFormState;
    onChange: (patch: Partial<MeetingFormState>) => void;
    meetingTypes: Array<{ id: number; name: string; color?: string }>;
    disabled?: boolean;
    showExistingMeetingLinkHint?: boolean;
    /** Deal agent / lead owner — forced into participants (and locked) when not chosen as host. */
    mustIncludeOwner?: { id: number; name: string } | null;
    /** True in edit mode — host is immutable after creation. */
    hostLocked?: boolean;
    /**
     * The record's already-resolved people (e.g. a follow-up's
     * `participant_users`, plus its host/creator) — passed straight through
     * to the host and participant pickers so an id already on the meeting
     * always shows its real name, even for someone outside the "employees"
     * directory those pickers search.
     */
    participantDirectory?: PersonOption[];
    /**
     * Which half to render, for a caller splitting the form across steps.
     *
     * "essentials" is just what the meeting is about — type and agenda, the
     * two things worth deciding before anything else. "details" is
     * everything about how it runs — when, the platform/link, host,
     * participants, reminders. Date/time/duration live in "details" rather
     * than "essentials" so picking a type doesn't get blocked on already
     * knowing the slot. Left undefined the whole form renders, which is what
     * every single-page caller (deal, lead, edit) wants and has always had.
     */
    section?: "essentials" | "details";
    /**
     * Timezone picker for the date/time. On for creates; edit forms turn it
     * off since the meeting keeps the zone it was booked in.
     */
    showTimezone?: boolean;
    /**
     * Saved meetings on an automatic-link platform only: asks the platform for
     * the link again when it failed. Resolves to the new link, or null when it
     * failed again (the caller says why).
     */
    onGenerateLink?: () => Promise<string | null>;
    /**
     * "columns" lays the whole form out in two columns, for wide dialogs (the
     * agent workspace): what and when on the left (type, record, agenda, time,
     * reminders), how on the right (platform, link, host, participants).
     * Reminders show without the More toggle, with the custom-reminder row
     * behind a button. `section` is ignored in this layout.
     */
    layout?: "stack" | "columns";
    /** Columns layout only: a field shown beside the meeting type (the record it books against). */
    relatedField?: ReactNode;
}

const REMINDER_UNIT_OPTIONS: Array<{
    value: Reminder["type"];
    labelKey: string;
}> = [
    { value: "minute", labelKey: "reminder_unit_minutes" },
    { value: "hour", labelKey: "reminder_unit_hours" },
    { value: "day", labelKey: "reminder_unit_days" },
];

const MODE_LABEL_KEYS: Record<MeetingMode, string> = {
    video: "platform_video_call",
    physical: "platform_physical",
    phone: "platform_phone",
};

export default function MeetingFormFields({
    form,
    onChange,
    meetingTypes,
    disabled = false,
    showExistingMeetingLinkHint = false,
    mustIncludeOwner = null,
    hostLocked = false,
    participantDirectory = [],
    section,
    showTimezone = true,
    onGenerateLink,
    layout = "stack",
    relatedField,
}: MeetingFormFieldsProps) {
    const { td } = useTd();
    const ui = useMeetingUiLabel();
    const { t } = useTranslation();
    const { props } = usePage();
    const userEmail = props.auth?.user?.email;
    const zohoAllowed = canUseZohoMeeting(userEmail);
    const hostFeatureEnabled = useMeetingHostFlag();
    const currentUserId = Number(props.auth?.user?.id) || null;
    // Who OL creates the Zoom meeting for, as the save stores it: the chosen
    // host; with no host (crm.meeting-host on) the default host followUpStore
    // saves, the deal agent / lead owner (DealFollowUp::defaultHostUserId),
    // else the signed-in user.
    const zoomDefaultOrganizerId =
        (hostFeatureEnabled && mustIncludeOwner?.id) || currentUserId;
    const zoomOrganizerId =
        (hostFeatureEnabled && form.hostId) || zoomDefaultOrganizerId;
    const zoomCalendarSync = isZoomCalendarSyncOn(props.featureFlags);
    // Editing: the saved organizer decides (the edit form's host may be a
    // default, not the saved one), which only the server knows; it checks on
    // save, so the form doesn't guess.
    const zoomOrganizerKnown = !hostLocked;
    const zoomStatus = useZoomAvailability(
        zoomOrganizerId,
        zoomCalendarSync && form.platform === "zoom" && zoomOrganizerKnown,
    );
    useEffect(() => {
        setZoomDefaultOrganizer(zoomDefaultOrganizerId);
    }, [zoomDefaultOrganizerId]);
    // Left empty, the Zoom meeting is created only when the organizer has
    // Zoom connected; otherwise a pasted link is required.
    const zoomAutoCreate = zoomCalendarSync && zoomStatus !== "not-connected";
    const zoomOrganizerIsSelf = zoomOrganizerId === currentUserId;
    // Zoom connected: OL creates the meeting, so the link field is hidden
    // until the user chooses to paste their own link.
    const [pasteOwnZoomLink, setPasteOwnZoomLink] = useState(false);
    const zoomLinkHidden =
        form.platform === "zoom" &&
        zoomCalendarSync &&
        zoomStatus === "connected" &&
        !form.meetingLink.trim() &&
        !pasteOwnZoomLink;
    const [showDuration, setShowDuration] = useState(Boolean(form.duration));
    const [showMore, setShowMore] = useState(form.reminders.length > 0);
    const [reminderTime, setReminderTime] = useState(1);
    const [reminderUnit, setReminderUnit] = useState<Reminder["type"]>("day");
    const [showCustomReminder, setShowCustomReminder] = useState(false);
    const customReminderOpen = layout !== "columns" || showCustomReminder;

    // "Today" on the picked timezone's calendar — the date/time are entered
    // in that zone, so its midnight decides what's bookable. Falls back to
    // the browser's local date (never `toISOString()`'s UTC one, which is a
    // day off near midnight) only while no timezone is set.
    const todayLocalDate = useMemo(() => {
        if (form.timezone) {
            try {
                return dayjs().tz(form.timezone).format("YYYY-MM-DD");
            } catch {
                // Unknown zone — use the browser's date below.
            }
        }
        const now = new Date();
        const year = now.getFullYear();
        const month = String(now.getMonth() + 1).padStart(2, "0");
        const day = String(now.getDate()).padStart(2, "0");
        return `${year}-${month}-${day}`;
    }, [form.timezone]);

    const mode = modeFromPlatform(form.platform);
    const isVideoMeeting = isVideoPlatform(form.platform);
    const isPhysicalMeeting = isPhysicalPlatform(form.platform);
    const autoLink = usesAutoMeetingLink(form.platform);
    const [generatingLink, setGeneratingLink] = useState(false);
    const needsManualLink = requiresManualMeetingLink(form.platform);
    const canOpenExternalCreate = supportsExternalMeetingCreate(form.platform);
    const physicalVenue: PhysicalVenue =
        form.platform === "physical" ? "physical" : "office";

    const meetingTypeTitle =
        meetingTypes
            .find((type) => type.id === form.meetingTypeId)
            ?.name?.trim() || "";

    const resolvedEndTime =
        form.endTime ||
        (form.startTime
            ? addMinutesToTime(form.startTime, form.duration ?? 30)
            : "");

    const externalCreateUrl = canOpenExternalCreate
        ? buildExternalMeetingCreateUrl(form.platform, {
              title: meetingTypeTitle || form.remark.trim() || "Meeting",
              date: form.date,
              startTime: form.startTime,
              endTime: resolvedEndTime,
              details: form.remark,
          })
        : null;

    const openExternalMeetingCreate = () => {
        if (!externalCreateUrl) return;
        window.open(externalCreateUrl, "_blank", "noopener,noreferrer");
    };

    const updateForm = (patch: Partial<MeetingFormState>) => {
        onChange(patch);
    };

    // Non-@hibarr.de users can't use Zoho — fall back to the next provider.
    useEffect(() => {
        if (!zohoAllowed && usesAutoMeetingLink(form.platform)) {
            updateForm({
                platform: defaultVideoProvider(false),
                meetingLink: "",
            });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- only react to Zoho eligibility / platform
    }, [zohoAllowed, form.platform]);

    const handleDurationSelect = (duration: number) => {
        const nextDuration = form.duration === duration ? null : duration;
        updateForm({
            duration: nextDuration,
            endTime:
                nextDuration && form.startTime
                    ? addMinutesToTime(form.startTime, nextDuration)
                    : form.endTime,
        });
    };

    const handleStartTimeChange = (startTime: string) => {
        updateForm({
            startTime,
            endTime:
                form.duration && startTime
                    ? addMinutesToTime(startTime, form.duration)
                    : form.endTime,
        });
    };

    const handleEndTimeChange = (endTime: string) => {
        const duration =
            form.startTime && endTime
                ? diffMinutesBetweenTimes(form.startTime, endTime)
                : null;

        updateForm({
            endTime,
            duration,
        });
    };

    const handleModeChange = (nextMode: MeetingMode) => {
        if (nextMode === mode) return;
        const nextPlatform = defaultPlatformForMode(nextMode, zohoAllowed);
        updateForm({
            platform: nextPlatform,
            meetingLink: "",
            locationDetail: "",
        });
    };

    const handleProviderChange = (provider: VideoProvider) => {
        if (provider === "zoho" && !zohoAllowed) return;
        updateForm({
            platform: provider,
            locationDetail: "",
            // Keep a pasted link when switching between manual providers;
            // clear when moving to/from Zoho auto-link.
            meetingLink:
                usesAutoMeetingLink(provider) ||
                usesAutoMeetingLink(form.platform)
                    ? ""
                    : form.meetingLink,
        });
    };

    const handlePhysicalVenueChange = (venue: PhysicalVenue) => {
        updateForm({
            platform: venue,
            meetingLink: "",
            locationDetail: venue === "physical" ? form.locationDetail : "",
        });
    };

    const isReminderAlreadyAdded = (candidate: Reminder) =>
        DEFAULT_MEETING_REMINDERS.some(
            (reminder) =>
                reminder.time === candidate.time &&
                reminder.type === candidate.type,
        ) ||
        form.reminders.some(
            (reminder) =>
                reminder.time === candidate.time &&
                reminder.type === candidate.type,
        );

    const canAddReminder =
        reminderTime >= 1 &&
        !isReminderAlreadyAdded({ time: reminderTime, type: reminderUnit });

    const handleAddReminder = () => {
        if (disabled || !canAddReminder) return;
        updateForm({
            reminders: [
                ...form.reminders,
                { time: reminderTime, type: reminderUnit },
            ],
        });
    };

    const typeField = (
        <>
                    <ModalField
                        label={t("pages.deals.workspace.meetings.meeting_type")}
                    >
                        <MenuSelect
                            fullWidth
                            value={form.meetingTypeId ?? ""}
                            placeholder={t(
                                "pages.deals.workspace.meetings.select_meeting_type",
                            )}
                            disabled={disabled || meetingTypes.length === 0}
                            options={meetingTypes.map((meetingType) => ({
                                value: meetingType.id,
                                label: meetingType.name,
                            }))}
                            onChange={(value) =>
                                updateForm({
                                    meetingTypeId:
                                        value === "" || value == null
                                            ? null
                                            : Number(value),
                                })
                            }
                        />
                    </ModalField>
        </>
    );

    const agendaField = (
        <>
                    <ModalField
                        label={t("pages.deals.workspace.meetings.agenda")}
                    >
                        <textarea
                            value={form.remark}
                            disabled={disabled}
                            onChange={(event) =>
                                updateForm({ remark: event.target.value })
                            }
                            placeholder={t(
                                "pages.deals.workspace.meetings.agenda_placeholder",
                            )}
                            rows={3}
                            style={{ resize: "vertical" }}
                        />
                    </ModalField>
        </>
    );

    const whenBlock = (
        <>
                    <div
                        className="mb-4 flex flex-col gap-3.5 p-4"
                        style={{
                            border: `1px solid ${T.BORDER}`,
                            borderRadius: 10,
                        }}
                    >
                        <div className="modal-field" style={{ marginBottom: 0 }}>
                            <label htmlFor="meeting-form-date">
                                {t("pages.deals.workspace.meetings.date_label")}
                            </label>
                            <input
                                id="meeting-form-date"
                                type="date"
                                value={form.date}
                                min={todayLocalDate}
                                disabled={disabled}
                                onChange={(event) =>
                                    updateForm({ date: event.target.value })
                                }
                            />
                        </div>

                        <div className="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
                            <div
                                className="modal-field"
                                style={{ marginBottom: 0 }}
                            >
                                <label htmlFor="meeting-form-start">
                                    {t(
                                        "pages.deals.workspace.meetings.start_time",
                                    )}
                                </label>
                                <input
                                    id="meeting-form-start"
                                    type="time"
                                    value={form.startTime}
                                    disabled={disabled}
                                    onChange={(event) =>
                                        handleStartTimeChange(
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>

                            <div
                                className="modal-field"
                                style={{ marginBottom: 0 }}
                            >
                                <label htmlFor="meeting-form-end">
                                    {t(
                                        "pages.deals.workspace.meetings.end_time",
                                    )}
                                </label>
                                <input
                                    id="meeting-form-end"
                                    type="time"
                                    value={form.endTime}
                                    disabled={disabled}
                                    onChange={(event) =>
                                        handleEndTimeChange(event.target.value)
                                    }
                                />
                            </div>
                        </div>

                        {form.startTime && (
                            <div>
                                <button
                                    type="button"
                                    onClick={() =>
                                        setShowDuration((current) => !current)
                                    }
                                    className="meeting-form-link"
                                >
                                    {showDuration
                                        ? t(
                                              "pages.deals.workspace.meetings.hide_duration",
                                          )
                                        : `+ ${t("pages.deals.workspace.meetings.add_duration")}`}
                                </button>
                                {showDuration && (
                                    <div className="mt-2 flex flex-wrap gap-2">
                                        {MEETING_DURATION_OPTIONS.map((option) => {
                                            const active =
                                                form.duration === option.value;

                                            return (
                                                <button
                                                    key={option.value}
                                                    type="button"
                                                    disabled={disabled}
                                                    onClick={() =>
                                                        handleDurationSelect(
                                                            option.value,
                                                        )
                                                    }
                                                    className="rounded-lg border px-4 py-2 text-[13px] font-semibold transition-colors"
                                                    style={{
                                                        fontFamily: "inherit",
                                                        borderColor: active
                                                            ? T.NAVY
                                                            : T.BORDER,
                                                        background: active
                                                            ? T.NAVY
                                                            : T.WHITE,
                                                        color: active
                                                            ? T.WHITE
                                                            : T.TEXT_MUTED,
                                                    }}
                                                >
                                                    {ui(option.label)}
                                                </button>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        )}

                        {showTimezone && (
                            <MeetingTimezoneField
                                value={form.timezone}
                                onChange={(timezone) =>
                                    updateForm({ timezone })
                                }
                                hostId={form.hostId}
                                disabled={disabled}
                                embedded
                            />
                        )}
                    </div>
        </>
    );

    const howFields = (
        <>
                    <ModalField
                        className="modal-field--section"
                        label={t("pages.deals.workspace.meetings.platform")}
                    >
                        <div className="flex flex-wrap gap-2">
                            {MEETING_MODE_OPTIONS.map((option) => {
                                const selected = mode === option.value;
                                return (
                                    <button
                                        key={option.value}
                                        type="button"
                                        disabled={disabled}
                                        aria-pressed={selected}
                                        onClick={() =>
                                            handleModeChange(option.value)
                                        }
                                        className="rounded-lg border px-3.5 py-2 text-[13px] font-semibold transition-colors"
                                        style={{
                                            fontFamily: "inherit",
                                            borderColor: selected
                                                ? T.BLUE_MID
                                                : T.BORDER,
                                            background: selected
                                                ? T.BLUE_LIGHT
                                                : T.WHITE,
                                            color: selected
                                                ? T.BLUE_DARK
                                                : T.TEXT,
                                            cursor: disabled
                                                ? "default"
                                                : "pointer",
                                        }}
                                    >
                                        {t(
                                            `pages.deals.workspace.meetings.${MODE_LABEL_KEYS[option.value]}`,
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                    </ModalField>

                    {isVideoMeeting && (
                        <ModalField
                            className="modal-field--section"
                            label={t("pages.meetings.ui.meeting_provider")}
                        >
                            <div className="meeting-form-providers grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {VIDEO_PROVIDER_OPTIONS.map((provider) => {
                                    const selected =
                                        form.platform === provider.value;
                                    const zohoLocked =
                                        provider.value === "zoho" &&
                                        !zohoAllowed;
                                    const optionDisabled =
                                        disabled || zohoLocked;
                                    const zohoTooltip = t("pages.meetings.ui.zoho_meeting_is_only_available_for_hibarr_de");

                                    const optionButton = (
                                        <button
                                            type="button"
                                            disabled={optionDisabled}
                                            aria-pressed={selected}
                                            aria-disabled={optionDisabled}
                                            onClick={() =>
                                                handleProviderChange(
                                                    provider.value,
                                                )
                                            }
                                            className="flex w-full items-center gap-2.5 rounded-lg border px-3 py-2.5 text-left transition-colors"
                                            style={{
                                                fontFamily: "inherit",
                                                borderColor: selected
                                                    ? T.BLUE_MID
                                                    : T.BORDER,
                                                background: selected
                                                    ? T.BLUE_LIGHT
                                                    : T.WHITE,
                                                cursor: optionDisabled
                                                    ? "not-allowed"
                                                    : "pointer",
                                                opacity: zohoLocked ? 0.55 : 1,
                                            }}
                                        >
                                            <img
                                                src={provider.logoUrl}
                                                alt=""
                                                width={22}
                                                height={22}
                                                className="h-[22px] w-[22px] flex-shrink-0 object-contain"
                                                style={{
                                                    filter: zohoLocked
                                                        ? "grayscale(1)"
                                                        : undefined,
                                                }}
                                            />
                                            <span
                                                className="text-[13px] font-semibold"
                                                style={{
                                                    fontFamily: "inherit",
                                                    color: selected
                                                        ? T.BLUE_DARK
                                                        : T.TEXT,
                                                }}
                                            >
                                                {td(provider.label, {
                                                    source: "en",
                                                })}
                                            </span>
                                        </button>
                                    );

                                    return zohoLocked ? (
                                        <span
                                            key={provider.value}
                                            title={zohoTooltip}
                                            className="block"
                                        >
                                            {optionButton}
                                        </span>
                                    ) : (
                                        <div key={provider.value}>
                                            {optionButton}
                                        </div>
                                    );
                                })}
                            </div>
                        </ModalField>
                    )}

                    {isPhysicalMeeting && (
                        <ModalField label={t("pages.meetings.ui.location")}>
                            <div className="flex flex-wrap gap-2">
                                {PHYSICAL_VENUE_OPTIONS.map((option) => {
                                    const selected =
                                        physicalVenue === option.value;
                                    return (
                                        <button
                                            key={option.value}
                                            type="button"
                                            disabled={disabled}
                                            aria-pressed={selected}
                                            onClick={() =>
                                                handlePhysicalVenueChange(
                                                    option.value,
                                                )
                                            }
                                            className="rounded-lg border px-3.5 py-2 text-[13px] font-semibold transition-colors"
                                            style={{
                                                fontFamily: "inherit",
                                                borderColor: selected
                                                    ? T.BLUE_MID
                                                    : T.BORDER,
                                                background: selected
                                                    ? T.BLUE_LIGHT
                                                    : T.WHITE,
                                                color: selected
                                                    ? T.BLUE_DARK
                                                    : T.TEXT,
                                                cursor: disabled
                                                    ? "default"
                                                    : "pointer",
                                            }}
                                        >
                                            {ui(option.label)}
                                        </button>
                                    );
                                })}
                            </div>
                            {physicalVenue === "physical" && (
                                <div className="mt-2">
                                    <input
                                        type="text"
                                        value={form.locationDetail}
                                        disabled={disabled}
                                        placeholder={t("pages.meetings.ui.enter_meeting_location")}
                                        onChange={(event) =>
                                            updateForm({
                                                locationDetail:
                                                    event.target.value,
                                            })
                                        }
                                    />
                                </div>
                            )}
                        </ModalField>
                    )}

                    {isVideoMeeting && autoLink && (
                        <ModalField
                            label={t(
                                "pages.deals.workspace.meetings.meeting_link",
                            )}
                        >
                            {form.meetingLink ? (
                                <div
                                    className="flex items-center gap-2.5 rounded-lg px-3 py-2.5"
                                    style={{
                                        background: T.BLUE_LIGHT,
                                        border: `1px solid ${T.BLUE_MID}`,
                                    }}
                                >
                                    <span
                                        className="flex h-7 w-7 flex-shrink-0 items-center justify-center rounded-md"
                                        style={{ background: T.WHITE }}
                                    >
                                        <Icon
                                            name="video"
                                            size={14}
                                            color={T.BLUE}
                                        />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <div
                                            className="text-[12px] font-semibold uppercase tracking-wide"
                                            style={{ color: T.BLUE }}
                                        >
                                            {t("pages.meetings.ui.zoho_meeting")}
                                        </div>
                                        <a
                                            href={form.meetingLink}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="block truncate text-xs font-medium no-underline"
                                            style={{ color: T.NAVY }}
                                            title={form.meetingLink}
                                        >
                                            {form.meetingLink}
                                        </a>
                                    </div>
                                    <a
                                        href={form.meetingLink}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        aria-label={t(
                                            "pages.deals.workspace.meetings.open_meeting_link",
                                        )}
                                        className="flex flex-shrink-0 items-center gap-1 rounded-md px-2 py-1 text-[12px] font-semibold no-underline"
                                        style={{
                                            background: T.BLUE,
                                            color: T.WHITE,
                                        }}
                                    >
                                        <Icon
                                            name="external-link"
                                            size={12}
                                            color={T.WHITE}
                                        />
                                        {t(
                                            "pages.deals.workspace.meetings.join",
                                        )}
                                    </a>
                                </div>
                            ) : (
                                <div
                                    className="flex items-start gap-2 rounded-lg px-3 py-2.5"
                                    style={{
                                        background: T.SURFACE_2,
                                        border: `1px dashed ${T.BORDER}`,
                                    }}
                                >
                                    <Icon
                                        name="video"
                                        size={14}
                                        color={T.TEXT_HINT}
                                    />
                                    <p
                                        className="text-[12px] leading-relaxed"
                                        style={{
                                            fontFamily: "inherit",
                                            color: T.TEXT_MUTED,
                                        }}
                                    >
                                        {t("pages.meetings.ui.a_zoho_meeting_link_will_be_generated")}
                                    </p>
                                    {onGenerateLink ? (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            className="ml-auto flex-shrink-0"
                                            disabled={disabled || generatingLink}
                                            loading={generatingLink}
                                            onClick={async () => {
                                                setGeneratingLink(true);
                                                try {
                                                    const link = await onGenerateLink();
                                                    if (link) onChange({ meetingLink: link });
                                                } finally {
                                                    setGeneratingLink(false);
                                                }
                                            }}
                                        >
                                            {t("pages.deals.workspace.meetings.generate_link")}
                                        </Button>
                                    ) : null}
                                </div>
                            )}
                            {form.meetingLink && (
                                <p className="meeting-form-hint">
                                    {showExistingMeetingLinkHint
                                        ? t(
                                              "pages.deals.workspace.meetings.existing_link_hint",
                                          )
                                        : t("pages.meetings.ui.this_event_will_also_be_created_and_added_to")}
                                </p>
                            )}
                        </ModalField>
                    )}

                    {isVideoMeeting && needsManualLink && (
                        <ModalField
                            label={t(
                                "pages.deals.workspace.meetings.meeting_link",
                            )}
                        >
                            {!zoomLinkHidden && (
                                <div className="flex items-stretch gap-2">
                                    <input
                                        type="url"
                                        inputMode="url"
                                        placeholder={
                                            form.platform === "zoom" && zoomAutoCreate
                                                ? t("pages.meetings.ui.zoom_link_optional_placeholder")
                                                : t("pages.meetings.ui.paste_your_meeting_link")
                                        }
                                        required={
                                            form.platform === "zoom" &&
                                            zoomCalendarSync &&
                                            !zoomAutoCreate
                                        }
                                        value={form.meetingLink}
                                        disabled={disabled}
                                        onChange={(event) =>
                                            updateForm({
                                                meetingLink: event.target.value,
                                            })
                                        }
                                        className="min-w-0 flex-1"
                                    />
                                    {canOpenExternalCreate ? (
                                        <button
                                            type="button"
                                            disabled={
                                                disabled || !externalCreateUrl
                                            }
                                            title={
                                                externalCreateUrl
                                                    ? form.platform === "zoom" ? t("pages.meetings.ui.open_zoom_to_create_the_meeting") : t("pages.meetings.ui.open_calendar_to_create_the_meeting_with_these")
                                                    : t("pages.meetings.ui.select_a_date_and_start_time_first")
                                            }
                                            aria-label={t("pages.meetings.ui.create_on_provider")}
                                            onClick={openExternalMeetingCreate}
                                            className="inline-flex shrink-0 items-center justify-center gap-1.5 rounded-lg px-3 text-[12px] font-bold transition-opacity hover:opacity-90"
                                            style={{
                                                fontFamily: "inherit",
                                                background: externalCreateUrl
                                                    ? T.NAVY
                                                    : T.SURFACE_2,
                                                color: externalCreateUrl
                                                    ? T.WHITE
                                                    : T.TEXT_HINT,
                                                border: `1px solid ${
                                                    externalCreateUrl
                                                        ? T.NAVY
                                                        : T.BORDER
                                                }`,
                                                cursor:
                                                    disabled || !externalCreateUrl
                                                        ? "not-allowed"
                                                        : "pointer",
                                                opacity:
                                                    disabled || !externalCreateUrl
                                                        ? 0.6
                                                        : 1,
                                                minHeight: 40,
                                                boxShadow: externalCreateUrl
                                                    ? "0 1px 3px rgba(10, 46, 93, 0.25)"
                                                    : "none",
                                            }}
                                        >
                                            <Icon
                                                name="external-link"
                                                size={15}
                                                color={
                                                    externalCreateUrl
                                                        ? T.WHITE
                                                        : T.TEXT_HINT
                                                }
                                            />
                                            <span>
                                                {t("pages.meetings.ui.open")}
                                            </span>
                                        </button>
                                    ) : null}
                                </div>
                            )}
                            {form.platform === "zoom" &&
                            zoomCalendarSync &&
                            zoomStatus === "connected" &&
                            !form.meetingLink.trim() ? (
                                // Like the Zoho note: OL makes the meeting.
                                <div
                                    className="mt-2 flex items-start gap-2 rounded-lg px-3 py-2.5"
                                    style={{
                                        background: T.SURFACE_2,
                                        border: `1px dashed ${T.BORDER}`,
                                    }}
                                >
                                    <Icon
                                        name="video"
                                        size={14}
                                        color={T.TEXT_HINT}
                                    />
                                    <p
                                        className="text-[12px] leading-relaxed"
                                        style={{
                                            fontFamily: "inherit",
                                            color: T.TEXT_MUTED,
                                        }}
                                    >
                                        {zoomOrganizerIsSelf
                                            ? t("pages.meetings.ui.a_zoom_meeting_will_be_created_in_your_account")
                                            : t("pages.meetings.ui.a_zoom_meeting_will_be_created_in_the_hosts_account")}
                                        {zoomLinkHidden && (
                                            <>
                                                {" "}
                                                <button
                                                    type="button"
                                                    disabled={disabled}
                                                    onClick={() =>
                                                        setPasteOwnZoomLink(true)
                                                    }
                                                    className="font-semibold underline"
                                                    style={{
                                                        fontFamily: "inherit",
                                                        color: T.NAVY,
                                                        background: "none",
                                                        border: "none",
                                                        padding: 0,
                                                        cursor: disabled
                                                            ? "not-allowed"
                                                            : "pointer",
                                                    }}
                                                >
                                                    {t("pages.meetings.ui.paste_a_zoom_link_instead")}
                                                </button>
                                            </>
                                        )}
                                    </p>
                                </div>
                            ) : form.platform === "zoom" &&
                              zoomCalendarSync &&
                              zoomStatus === "not-connected" ? (
                                <p
                                    className="meeting-form-hint"
                                    style={{ color: T.TEXT_MUTED }}
                                >
                                    {zoomOrganizerIsSelf
                                        ? t("pages.meetings.ui.zoom_not_connected_paste_the_link_you")
                                        : t("pages.meetings.ui.zoom_not_connected_paste_the_link_host")}
                                </p>
                            ) : (
                                <p className="meeting-form-hint">
                                    {canOpenExternalCreate
                                        ? form.platform === "zoom" && zoomAutoCreate
                                            ? t("pages.meetings.ui.copy_the_join_link_from_zoom_and_paste_it_here")
                                            : form.platform === "zoom"
                                              ? t("pages.meetings.ui.copy_the_join_link_from_your_video_provider_and")
                                              : t("pages.meetings.ui.use_the_button_to_open_a_prefilled_calendar")
                                        : t("pages.meetings.ui.copy_the_join_link_from_your_video_provider_and")}
                                </p>
                            )}
                        </ModalField>
                    )}
        </>
    );

    const hostField = (
        <>
                    {hostFeatureEnabled && (
                        <ModalField
                            label={t(
                                "pages.deals.workspace.meetings.host_field",
                            )}
                        >
                            <HostField
                                value={form.hostId}
                                knownPeople={participantDirectory}
                                onChange={(hostId) => {
                                    // The host is tracked separately — never also a participant.
                                    const withoutNewHost =
                                        form.participants.filter(
                                            (id) => id !== hostId,
                                        );
                                    // The deal agent / lead owner must stay on the meeting
                                    // as a locked participant the moment they're no
                                    // longer the host — add them immediately rather than
                                    // waiting for a save round-trip.
                                    const mustIncludeId =
                                        mustIncludeOwner &&
                                        mustIncludeOwner.id !== hostId
                                            ? mustIncludeOwner.id
                                            : null;
                                    const participants =
                                        mustIncludeId !== null &&
                                        !withoutNewHost.includes(mustIncludeId)
                                            ? [mustIncludeId, ...withoutNewHost]
                                            : withoutNewHost;

                                    updateForm({ hostId, participants });
                                }}
                                disabled={disabled || hostLocked}
                            />
                            {mustIncludeOwner &&
                                mustIncludeOwner.id !== form.hostId && (
                                    <p className="meeting-form-hint">
                                        {t("pages.meetings.ui.if_they_arent_the_host_name_will_be_added_to", { name: mustIncludeOwner.name })}
                                    </p>
                                )}
                            {!hostLocked && form.hostId && (
                                <p className="meeting-form-hint">
                                    {t("pages.meetings.ui.the_host_cant_be_changed_after_this_meeting_is")}
                                </p>
                            )}
                        </ModalField>
                    )}
        </>
    );

    const participantsField = (
        <>
                    <ModalField
                        label={t(
                            "pages.deals.workspace.meetings.participants_field",
                        )}
                    >
                        <AssigneeField
                            value={
                                hostFeatureEnabled
                                    ? form.participants.filter(
                                          (id) => id !== form.hostId,
                                      )
                                    : form.participants
                            }
                            knownPeople={participantDirectory}
                            onChange={(participants) =>
                                updateForm({ participants })
                            }
                            disabled={disabled}
                            lockedIds={
                                hostFeatureEnabled &&
                                mustIncludeOwner &&
                                mustIncludeOwner.id !== form.hostId
                                    ? [mustIncludeOwner.id]
                                    : []
                            }
                            excludeIds={
                                hostFeatureEnabled && form.hostId != null
                                    ? [form.hostId]
                                    : []
                            }
                            lockedRemovalMessage={(name) =>
                                t("pages.meetings.ui.name_cant_be_removed_because_they_are_the_deal", { name })
                            }
                        />
                    </ModalField>
        </>
    );

    const remindersField = (
        <>
                            <ModalField
                                className="modal-field--section"
                                label={t(
                                    "pages.deals.workspace.meetings.reminders",
                                )}
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    {DEFAULT_MEETING_REMINDERS.map(
                                        (reminder) => (
                                            <span
                                                key={reminderLabel(reminder)}
                                                className="dr-pill dr-pill-gray"
                                            >
                                                {layout === "columns" && (
                                                    <Icon name="lock" size={11} />
                                                )}
                                                {td(reminderLabel(reminder), {
                                                    source: "en",
                                                })}
                                            </span>
                                        ),
                                    )}
                                    {form.reminders.map((reminder, index) => (
                                        <span
                                            key={`custom-${index}`}
                                            className="dr-pill dr-pill-blue"
                                            style={{
                                                fontSize: 12,
                                                padding: "5px 6px 5px 12px",
                                                gap: 6,
                                            }}
                                        >
                                            {td(reminderLabel(reminder), {
                                                source: "en",
                                            })}
                                            <button
                                                type="button"
                                                disabled={disabled}
                                                aria-label={`${t("pages.deals.workspace.meetings.remove_reminder")} ${reminderLabel(reminder)}`}
                                                onClick={() =>
                                                    updateForm({
                                                        reminders:
                                                            form.reminders.filter(
                                                                (_, i) =>
                                                                    i !== index,
                                                            ),
                                                    })
                                                }
                                                style={{
                                                    background:
                                                        "rgba(20,83,140,0.12)",
                                                    border: "none",
                                                    cursor: "pointer",
                                                    color: T.BLUE_DARK,
                                                    display: "flex",
                                                    alignItems: "center",
                                                    justifyContent: "center",
                                                    borderRadius: "50%",
                                                    width: 16,
                                                    height: 16,
                                                    padding: 0,
                                                }}
                                            >
                                                <Icon name="x" size={11} />
                                            </button>
                                        </span>
                                    ))}
                                </div>

                                {customReminderOpen ? (
                                <div
                                    className="mt-3 rounded-lg"
                                    style={{
                                        background: T.SURFACE_2,
                                        border: `1px solid ${T.BORDER}`,
                                        padding: "11px 12px",
                                    }}
                                >
                                    <div
                                        className="mb-2 text-[12px] font-semibold uppercase"
                                        style={{
                                            fontFamily: "inherit",
                                            color: T.TEXT_HINT,
                                            letterSpacing: "0.05em",
                                        }}
                                    >
                                        {t(
                                            "pages.deals.workspace.meetings.add_custom_reminder",
                                        )}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <input
                                            type="number"
                                            min={1}
                                            value={reminderTime}
                                            disabled={disabled}
                                            aria-label={t(
                                                "pages.deals.workspace.meetings.reminder_amount",
                                            )}
                                            onChange={(event) =>
                                                setReminderTime(
                                                    Math.max(
                                                        1,
                                                        Math.floor(
                                                            Number(
                                                                event.target
                                                                    .value,
                                                            ) || 1,
                                                        ),
                                                    ),
                                                )
                                            }
                                            style={{
                                                width: 68,
                                                textAlign: "center",
                                            }}
                                        />
                                        <div style={{ flex: 1, minWidth: 0 }}>
                                            <MenuSelect
                                                fullWidth
                                                size="sm"
                                                value={reminderUnit}
                                                disabled={disabled}
                                                placeholder={t(
                                                    "pages.deals.workspace.meetings.reminder_unit",
                                                )}
                                                options={REMINDER_UNIT_OPTIONS.map(
                                                    (option) => ({
                                                        value: option.value,
                                                        label: t(
                                                            `pages.deals.workspace.meetings.${option.labelKey}`,
                                                        ),
                                                    }),
                                                )}
                                                onChange={(value) =>
                                                    setReminderUnit(
                                                        String(
                                                            value,
                                                        ) as Reminder["type"],
                                                    )
                                                }
                                            />
                                        </div>
                                        <span
                                            className="text-[12px]"
                                            style={{
                                                fontFamily: "inherit",
                                                color: T.TEXT_MUTED,
                                                whiteSpace: "nowrap",
                                            }}
                                        >
                                            {t(
                                                "pages.deals.workspace.meetings.before",
                                            )}
                                        </span>
                                        <Button
                                            variant="primary"
                                            size="sm"
                                            disabled={
                                                disabled || !canAddReminder
                                            }
                                            title={
                                                !canAddReminder
                                                    ? t(
                                                          "pages.deals.workspace.meetings.reminder_already_added",
                                                      ) ||
                                                      "That reminder is already included (defaults cover 1h, 30m, 15m, and 5m)"
                                                    : undefined
                                            }
                                            onClick={handleAddReminder}
                                        >
                                            {t("pages.deals.common.add")}
                                        </Button>
                                    </div>
                                    {!canAddReminder && reminderTime >= 1 ? (
                                        <p className="meeting-form-hint">
                                            {t("pages.meetings.ui.a_5_minute_reminder_is_already_included_by")}
                                        </p>
                                    ) : null}
                                </div>
                                ) : (
                                    <button
                                        type="button"
                                        className="meeting-form-add-reminder"
                                        disabled={disabled}
                                        onClick={() => setShowCustomReminder(true)}
                                    >
                                        + {t("pages.deals.workspace.meetings.add_custom_reminder")}
                                    </button>
                                )}

                                <p className="meeting-form-hint">
                                    {t(
                                        "pages.deals.workspace.meetings.default_reminders_hint",
                                    )}
                                </p>
                            </ModalField>
        </>
    );

    const showEssentials = section !== "details";
    const showDetails = section !== "essentials";

    if (layout === "columns") {
        return (
            <div className="meeting-form-fields meeting-form-fields--columns">
                <div className="meeting-form-fields__col">
                    <div className="meeting-form-fields__pair">
                        {typeField}
                        {relatedField}
                    </div>
                    {agendaField}
                    <div className="meeting-form-fields__when">
                        <div className="modal-field">
                            <label htmlFor="meeting-form-date">
                                {t("pages.deals.workspace.meetings.date_label")}
                            </label>
                            <input
                                id="meeting-form-date"
                                type="date"
                                value={form.date}
                                min={todayLocalDate}
                                disabled={disabled}
                                onChange={(event) =>
                                    updateForm({ date: event.target.value })
                                }
                            />
                        </div>
                        <div className="modal-field">
                            <label htmlFor="meeting-form-start">
                                {t("pages.deals.workspace.meetings.start_time")}
                            </label>
                            <input
                                id="meeting-form-start"
                                type="time"
                                value={form.startTime}
                                disabled={disabled}
                                onChange={(event) =>
                                    handleStartTimeChange(event.target.value)
                                }
                            />
                        </div>
                        <div className="modal-field">
                            <label htmlFor="meeting-form-end">
                                {t("pages.deals.workspace.meetings.end_time")}
                            </label>
                            <input
                                id="meeting-form-end"
                                type="time"
                                value={form.endTime}
                                disabled={disabled}
                                onChange={(event) =>
                                    handleEndTimeChange(event.target.value)
                                }
                            />
                            {form.startTime && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        setShowDuration((current) => !current)
                                    }
                                    className="meeting-form-link meeting-form-fields__under"
                                >
                                    {showDuration
                                        ? t(
                                              "pages.deals.workspace.meetings.hide_duration",
                                          )
                                        : `+ ${t("pages.deals.workspace.meetings.add_duration")}`}
                                </button>
                            )}
                        </div>
                        {showTimezone && (
                            <div className="modal-field">
                                <label>
                                    {t("pages.deals.workspace.meetings.timezone")}
                                </label>
                                <div className="meeting-form-fields__tz">
                                    <MeetingTimezoneField
                                        value={form.timezone}
                                        onChange={(timezone) =>
                                            updateForm({ timezone })
                                        }
                                        hostId={form.hostId}
                                        disabled={disabled}
                                    />
                                </div>
                            </div>
                        )}
                        {form.startTime && showDuration && (
                            <div className="meeting-form-fields__durations">
                                {MEETING_DURATION_OPTIONS.map((option) => (
                                    <button
                                        key={option.value}
                                        type="button"
                                        disabled={disabled}
                                        aria-pressed={
                                            form.duration === option.value
                                        }
                                        onClick={() =>
                                            handleDurationSelect(option.value)
                                        }
                                    >
                                        {ui(option.label)}
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                    {remindersField}
                </div>
                <div className="meeting-form-fields__col">
                    {howFields}
                    <div className="meeting-form-fields__pair">
                        {hostField}
                        {participantsField}
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div className="meeting-form-fields">
            {showEssentials && (
                <>
                    {typeField}
                    {agendaField}
                </>
            )}

            {showDetails && (
                <>
                    {/* Date, time, duration and timezone are one decision —
                        grouped in a single block so they read as a unit. The
                        inner fields drop ModalField's bottom margin; the
                        block's gap spaces them instead. */}
                    {whenBlock}
                    {howFields}
                    {hostField}
                    {participantsField}

                    <div className="mb-3">
                        <button
                            type="button"
                            onClick={() => setShowMore((current) => !current)}
                            className="meeting-form-link inline-flex items-center gap-1.5"
                        >
                            <Icon
                                name={showMore ? "chevron-up" : "chevron-down"}
                                size={12}
                                color={T.BLUE}
                            />
                            {showMore
                                ? t("pages.deals.common.less")
                                : t("pages.deals.common.more")}
                        </button>
                    </div>

                    {showMore && (
                        <div
                            className="space-y-3 pt-3"
                            style={{ borderTop: `1px solid ${T.BORDER}` }}
                        >
                            {remindersField}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
